<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Restaurant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class ActivityLogIndexTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function log(Restaurant $r, string $action, string $description = 'Événement', ?string $localTime = null): ActivityLog
    {
        $log = ActivityLog::create([
            'restaurant_id' => $r->id,
            'user_name' => 'Awa Koffi',
            'action' => $action,
            'description' => $description,
            'entity_type' => 'general',
            'old_values' => [],
            'new_values' => [],
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);

        if ($localTime) {
            $at = Carbon::parse($localTime, 'Africa/Porto-Novo')->setTimezone(config('app.timezone'));
            $log->forceFill(['created_at' => $at])->save();
        }

        return $log;
    }

    private function seedMixed(Restaurant $r): void
    {
        $this->log($r, 'payment.processed', 'Commande #A payée (Espèces)');
        $this->log($r, 'payment.processed', 'Commande #B payée (Moov Money)');
        $this->log($r, 'order.created', 'Commande #C créée');
        $this->log($r, 'menu.item_updated', 'Plat modifié');
        $this->log($r, 'restaurant.fiscal_settings_updated', 'Paramètres fiscaux mis à jour');
        $this->log($r, 'user.created', 'Compte créé : fatou');
    }

    private function actAs(Restaurant $r, string $role): void
    {
        Sanctum::actingAs($this->makeUser($r, $role));
    }

    public function test_only_admin_and_manager_can_read_the_journal(): void
    {
        $r = $this->makeRestaurant();

        foreach (['cashier', 'waiter', 'kitchen'] as $role) {
            $this->actAs($r, $role);
            $this->getJson('/api/logs')->assertForbidden();
        }
        foreach (['admin', 'manager'] as $role) {
            $this->actAs($r, $role);
            $this->getJson('/api/logs')->assertOk();
        }
    }

    public function test_each_restaurant_only_sees_its_own_events(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();
        $this->log($a, 'order.created', 'Chez A');
        $this->log($b, 'order.created', 'Chez B');

        $this->actAs($a, 'admin');
        $response = $this->getJson('/api/logs')->assertOk();

        $this->assertSame(['Chez A'], array_column($response->json('data'), 'description'));
        $this->assertSame(1, $response->json('counts.total'));
    }

    public function test_rows_carry_category_badge_and_operational_flag_and_hide_internals(): void
    {
        $r = $this->makeRestaurant();
        $this->log($r, 'payment.processed', 'Commande #A payée');
        $this->log($r, 'foo.bar', 'Action inconnue');
        $this->actAs($r, 'admin');

        $rows = collect($this->getJson('/api/logs')->assertOk()->json('data'))->keyBy('action');

        $this->assertSame('Paiements', $rows['payment.processed']['category']);
        $this->assertSame('Paiement', $rows['payment.processed']['badge']);
        $this->assertTrue($rows['payment.processed']['is_operational']);
        $this->assertSame('Paramètres', $rows['foo.bar']['category']);
        $this->assertFalse($rows['foo.bar']['is_operational']);
        $this->assertEqualsCanonicalizing(
            ['id', 'action', 'description', 'user_name', 'entity_type', 'entity_id', 'ip_address', 'created_at', 'category', 'badge', 'is_operational'],
            array_keys($rows['payment.processed'])
        );
    }

    public function test_counts_by_scope_and_category_ignore_the_category_and_scope_filters(): void
    {
        $r = $this->makeRestaurant();
        $this->seedMixed($r);
        $this->actAs($r, 'admin');

        $counts = $this->getJson('/api/logs')->assertOk()->json('counts');

        $this->assertSame(6, $counts['total']);
        $this->assertSame(3, $counts['operational']);
        $this->assertSame(3, $counts['audit']);
        $this->assertEquals(
            ['Paiements' => 2, 'Commandes' => 1, 'Tables' => 0, 'Menu' => 1, 'Stock' => 0, 'Paramètres' => 1, 'Connexions' => 0, 'Utilisateurs' => 1],            $counts['categories']
        );

        $filtered = $this->getJson('/api/logs?category=Paiements')->assertOk();
        $this->assertCount(2, $filtered->json('data'));
        $this->assertSame(2, $filtered->json('total'));
        $this->assertSame(6, $filtered->json('counts.total'));
    }

    public function test_scope_separates_operational_events_from_audit_events(): void
    {
        $r = $this->makeRestaurant();
        $this->seedMixed($r);
        $this->actAs($r, 'manager');

        $operational = array_column($this->getJson('/api/logs?scope=operational')->json('data'), 'action');
        $audit = array_column($this->getJson('/api/logs?scope=audit')->json('data'), 'action');
        sort($operational);
        sort($audit);

        $this->assertSame(['order.created', 'payment.processed', 'payment.processed'], $operational);
        $this->assertSame(['menu.item_updated', 'restaurant.fiscal_settings_updated', 'user.created'], $audit);
    }

    public function test_search_looks_in_the_description_and_the_counts_follow_it(): void
    {
        $r = $this->makeRestaurant();
        $this->seedMixed($r);
        $this->actAs($r, 'admin');

        $response = $this->getJson('/api/logs?search=moov')->assertOk();
        $this->assertSame(['Commande #B payée (Moov Money)'], array_column($response->json('data'), 'description'));
        $this->assertSame(1, $response->json('counts.total'));

        $this->assertSame(['Compte créé : fatou'], array_column($this->getJson('/api/logs?search=fatou')->json('data'), 'description'));
    }

    public function test_search_treats_percent_and_underscore_as_plain_characters(): void
    {
        $r = $this->makeRestaurant();
        $this->seedMixed($r);
        $this->actAs($r, 'admin');

               // « % » n'est dans aucune ligne : pris pour un joker, il ferait sortir tout le journal
        $this->assertSame(0, $this->getJson('/api/logs?search=%25')->json('counts.total'));

        // « _ » n'est que dans deux actions : pris pour un joker, il en ferait sortir six
        $response = $this->getJson('/api/logs?search=_')->assertOk();
        $actions = array_column($response->json('data'), 'action');
        sort($actions);
        $this->assertSame(['menu.item_updated', 'restaurant.fiscal_settings_updated'], $actions);
    }

    public function test_the_period_follows_the_restaurant_day(): void
    {
        $r = $this->makeRestaurant();
        $this->log($r, 'order.created', 'Avant minuit', '2026-11-30 23:30');
        $this->log($r, 'order.created', 'Après minuit', '2026-12-01 00:30');
        $this->actAs($r, 'admin');

        $dec = $this->getJson('/api/logs?date_from=2026-12-01&date_to=2026-12-01');
        $nov = $this->getJson('/api/logs?date_from=2026-11-30&date_to=2026-11-30');
        $both = $this->getJson('/api/logs?date_from=2026-11-30&date_to=2026-12-01');

        $this->assertSame(['Après minuit'], array_column($dec->json('data'), 'description'));
        $this->assertSame(['Avant minuit'], array_column($nov->json('data'), 'description'));
        $this->assertSame(2, $both->json('counts.total'));
    }

    public function test_the_journal_is_paginated(): void
    {
        $r = $this->makeRestaurant();
        for ($i = 1; $i <= 55; $i++) {
            $this->log($r, 'order.created', "Commande {$i}");
        }
        $this->actAs($r, 'admin');

        $first = $this->getJson('/api/logs')->assertOk();
        $this->assertCount(50, $first->json('data'));
        $this->assertSame(2, $first->json('last_page'));
        $this->assertSame(55, $first->json('total'));

        $this->assertCount(5, $this->getJson('/api/logs?page=2')->json('data'));
        $this->assertSame(3, $this->getJson('/api/logs?per_page=20')->json('last_page'));
    }

    public function test_invalid_filters_are_refused(): void
    {
        $r = $this->makeRestaurant();
        $this->actAs($r, 'admin');

        $this->getJson('/api/logs?category=Inconnue')->assertStatus(422);
        $this->getJson('/api/logs?scope=tout')->assertStatus(422);
        $this->getJson('/api/logs?date_from=pas-une-date')->assertStatus(422);
        $this->getJson('/api/logs?per_page=1000')->assertStatus(422);
    }
}
