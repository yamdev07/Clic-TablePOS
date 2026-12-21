<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockMovementTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
    }

    private function actAs(string $role): User
    {
        $user = User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => $role,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function ingredient(array $attributes = [], ?Restaurant $restaurant = null): StockIngredient
    {
        return StockIngredient::factory()->create(array_merge([
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
        ], $attributes));
    }

    private function restock(StockIngredient $ingredient, array $data)
    {
        return $this->postJson("/api/stock/ingredients/{$ingredient->id}/restock", $data);
    }

    private function adjust(StockIngredient $ingredient, array $data)
    {
        return $this->postJson("/api/stock/ingredients/{$ingredient->id}/adjust", $data);
    }

    private function movement(StockIngredient $ingredient, array $attributes = []): StockMovement
    {
        return StockMovement::unguarded(fn () => StockMovement::create(array_merge([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $ingredient->restaurant_id,
            'stock_ingredient_id' => $ingredient->id,
            'ingredient_name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'type' => 'restock',
            'delta' => 1,
            'quantity_before' => 0,
            'quantity_after' => 1,
            'movement_date' => now()->toDateString(),
        ], $attributes)));
    }

    public function test_only_admin_and_manager_can_use_the_movements(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 5]);

        foreach (['waiter', 'kitchen', 'cashier'] as $role) {
            $this->actAs($role);

            $this->getJson('/api/stock/movements')->assertForbidden();
            $this->restock($riz, ['quantity' => 1])->assertForbidden();
            $this->adjust($riz, ['direction' => 'remove', 'quantity' => 1, 'reason' => 'Casse'])->assertForbidden();
        }

        $this->assertEquals(5, $riz->fresh()->quantity);
        $this->assertSame(0, StockMovement::count());

        $this->actAs('manager');
        $this->getJson('/api/stock/movements')->assertOk();
    }

    public function test_a_restock_adds_to_the_stock_and_is_recorded(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 2, 'min_threshold' => 4, 'preferred_supplier' => null]);
        $this->actAs('manager');
        $date = now()->subDays(2)->toDateString();

        $this->restock($riz, ['quantity' => 10.5, 'date' => $date, 'supplier' => 'Sodigros', 'note' => 'BL-204'])
            ->assertCreated()
            ->assertJsonPath('ingredient.status', 'ok')
            ->assertJsonPath('movement.type', 'restock');

        $fresh = $riz->fresh();
        $this->assertEquals(12.5, $fresh->quantity);
        $this->assertSame('Sodigros', $fresh->preferred_supplier);
        $this->assertNotNull($fresh->last_restocked_at);

        $movement = StockMovement::first();
        $this->assertSame('restock', $movement->type);
        $this->assertEquals(10.5, $movement->delta);
        $this->assertEquals(2, $movement->quantity_before);
        $this->assertEquals(12.5, $movement->quantity_after);
        $this->assertSame('Sodigros', $movement->supplier);
        $this->assertSame('BL-204', $movement->note);
        $this->assertSame($date, $movement->movement_date->toDateString());
        $this->assertSame('manager', $movement->performed_by_role);
    }

    public function test_invalid_restocks_are_refused(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 5]);
        $this->actAs('admin');

        $cases = [
            [[], 'quantity', 'La quantité est obligatoire.'],
            [['quantity' => 0], 'quantity', 'La quantité doit être supérieure à 0.'],
            [['quantity' => -2], 'quantity', 'La quantité doit être supérieure à 0.'],
            [['quantity' => 'abc'], 'quantity', 'La quantité doit être un nombre.'],
            [['quantity' => 1, 'date' => now()->addDays(2)->toDateString()], 'date', 'La date ne peut pas être dans le futur.'],
            [['quantity' => 1, 'date' => 'hier'], 'date', 'La date doit être au format AAAA-MM-JJ.'],
            [['quantity' => 1, 'supplier' => str_repeat('a', 101)], 'supplier', 'Le nom du fournisseur est trop long.'],
            [['quantity' => 1, 'note' => str_repeat('a', 256)], 'note', 'La note est trop longue.'],
        ];

        foreach ($cases as [$data, $field, $message]) {
            $this->restock($riz, $data)->assertStatus(422)->assertJsonPath("errors.{$field}.0", $message);
        }

        $this->assertEquals(5, $riz->fresh()->quantity);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_adjustment_removes_or_adds_stock(): void
    {
        $sel = $this->ingredient(['name' => 'Sel', 'quantity' => 10]);
        $this->actAs('manager');

        $this->adjust($sel, ['direction' => 'remove', 'quantity' => 2.5, 'reason' => 'Perte / Gaspillage', 'note' => 'Bidon renversé'])
            ->assertCreated()
            ->assertJsonPath('movement.type', 'adjustment')
            ->assertJsonPath('movement.adjustment_reason', 'Perte / Gaspillage');

        $this->assertEquals(7.5, $sel->fresh()->quantity);

        $this->adjust($sel, ['direction' => 'add', 'quantity' => 1, 'reason' => 'Correction inventaire'])->assertCreated();

        $this->assertEquals(8.5, $sel->fresh()->quantity);

        $removal = StockMovement::where('note', 'Bidon renversé')->first();
        $this->assertEquals(-2.5, $removal->delta);
        $this->assertEquals(10, $removal->quantity_before);
        $this->assertEquals(7.5, $removal->quantity_after);
        $this->assertSame('manager', $removal->performed_by_role);
    }

    public function test_a_removal_cannot_bring_the_stock_below_zero(): void
    {
        $huile = $this->ingredient(['name' => 'Huile', 'unit' => 'L', 'quantity' => 3]);
        $this->actAs('admin');

        $this->adjust($huile, ['direction' => 'remove', 'quantity' => 5, 'reason' => 'Casse'])->assertCreated();

        $this->assertEquals(0, $huile->fresh()->quantity);

        $movement = StockMovement::first();
        $this->assertEquals(-3, $movement->delta);
        $this->assertEquals(3, $movement->quantity_before);
        $this->assertEquals(0, $movement->quantity_after);
    }

    public function test_removing_from_an_empty_stock_is_refused(): void
    {
        $huile = $this->ingredient(['name' => 'Huile', 'quantity' => 0]);
        $this->actAs('admin');

        $this->adjust($huile, ['direction' => 'remove', 'quantity' => 1, 'reason' => 'Casse'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Le stock de cet ingrédient est déjà à 0.');

        $this->assertSame(0, StockMovement::count());

        $this->adjust($huile, ['direction' => 'add', 'quantity' => 1, 'reason' => 'Correction inventaire'])->assertCreated();
        $this->assertEquals(1, $huile->fresh()->quantity);
    }

    public function test_invalid_adjustments_are_refused(): void
    {
        $sel = $this->ingredient(['name' => 'Sel', 'quantity' => 10]);
        $this->actAs('admin');

        $cases = [
            [['direction' => 'remove', 'quantity' => 1, 'reason' => 'Vol'], 'reason', "Ce motif n'existe pas."],
            [['direction' => 'remove', 'quantity' => 1], 'reason', 'Choisissez un motif.'],
            [['direction' => 'sideways', 'quantity' => 1, 'reason' => 'Casse'], 'direction', 'Sens invalide.'],
            [['quantity' => 1, 'reason' => 'Casse'], 'direction', 'Choisissez le sens du mouvement.'],
            [['direction' => 'add', 'quantity' => 0, 'reason' => 'Casse'], 'quantity', 'La quantité doit être supérieure à 0.'],
            [['direction' => 'add', 'quantity' => 1, 'reason' => 'Casse', 'note' => str_repeat('a', 256)], 'note', 'La note est trop longue.'],
        ];

        foreach ($cases as [$data, $field, $message]) {
            $this->adjust($sel, $data)->assertStatus(422)->assertJsonPath("errors.{$field}.0", $message);
        }

        $this->assertEquals(10, $sel->fresh()->quantity);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_ingredient_of_another_restaurant_or_an_archived_one_cannot_be_moved(): void
    {
        $foreign = $this->ingredient(['name' => 'Farine', 'quantity' => 5], Restaurant::factory()->create());
        $archived = $this->ingredient(['name' => 'Ancien', 'quantity' => 5]);
        $archived->delete();
        $this->actAs('admin');

        foreach ([$foreign, $archived] as $ingredient) {
            $this->restock($ingredient, ['quantity' => 1])->assertNotFound();
            $this->adjust($ingredient, ['direction' => 'add', 'quantity' => 1, 'reason' => 'Casse'])->assertNotFound();
        }

        $this->assertSame(0, StockMovement::count());
    }

    public function test_the_history_is_isolated_and_newest_first(): void
    {
        $riz = $this->ingredient(['name' => 'Riz']);
        $foreign = $this->ingredient(['name' => 'Farine'], Restaurant::factory()->create());

        $this->movement($riz, ['note' => 'ancien', 'created_at' => now()->subMinutes(10)]);
        $this->movement($riz, ['note' => 'milieu', 'created_at' => now()->subMinutes(5)]);
        $this->movement($riz, ['note' => 'récent', 'created_at' => now()]);
        $this->movement($foreign, ['note' => 'étranger']);
        $this->actAs('admin');

        $response = $this->getJson('/api/stock/movements')->assertOk();

        $this->assertSame(['récent', 'milieu', 'ancien'], collect($response->json('data'))->pluck('note')->all());
        $this->assertSame(3, $response->json('meta.total'));
        $this->assertArrayNotHasKey('restaurant_id', $response->json('data.0'));
    }

    public function test_the_history_can_be_filtered_and_searched(): void
    {
        $riz = $this->ingredient(['name' => 'Riz']);
        $huile = $this->ingredient(['name' => 'Huile']);

        $this->movement($riz, ['type' => 'restock', 'supplier' => 'Sodigros', 'note' => 'BL-204']);
        $this->movement($huile, ['type' => 'kitchen', 'delta' => -1, 'order_number' => 'ORD-20261221-ABC123']);
        $this->movement($riz, ['type' => 'adjustment', 'performed_by' => 'Awa Koffi', 'adjustment_reason' => 'Casse']);
        $this->actAs('admin');

        $count = fn (string $query) => count($this->getJson("/api/stock/movements?{$query}")->assertOk()->json('data'));

        $this->assertSame(1, $count('type=restock'));
        $this->assertSame(1, $count('type=kitchen'));
        $this->assertSame(1, $count('type=adjustment'));
        $this->assertSame(1, $count('search=Huile'));
        $this->assertSame(1, $count('search=Sodigros'));
        $this->assertSame(1, $count('search=ABC123'));
        $this->assertSame(1, $count('search=Awa'));
        $this->assertSame(1, $count('search=BL-204'));
        $this->assertSame(0, $count('search=Introuvable'));

        $this->getJson('/api/stock/movements?type=inconnu')->assertStatus(422)->assertJsonPath('errors.type.0', 'Type de mouvement inconnu.');
        $this->getJson('/api/stock/movements?per_page=0')->assertStatus(422);
        $this->getJson('/api/stock/movements?per_page=101')->assertStatus(422);
    }

    public function test_the_history_is_paginated(): void
    {
        $riz = $this->ingredient(['name' => 'Riz']);

        foreach (range(1, 5) as $i) {
            $this->movement($riz, ['note' => "mouvement {$i}", 'created_at' => now()->subMinutes(10 - $i)]);
        }

        $this->actAs('manager');

        $second = $this->getJson('/api/stock/movements?per_page=2&page=2')->assertOk();

        $this->assertCount(2, $second->json('data'));
        $this->assertSame(2, $second->json('meta.current_page'));
        $this->assertSame(3, $second->json('meta.last_page'));
        $this->assertSame(2, $second->json('meta.per_page'));
        $this->assertSame(5, $second->json('meta.total'));

        $this->assertCount(1, $this->getJson('/api/stock/movements?per_page=2&page=3')->json('data'));
    }

    public function test_restocks_and_adjustments_are_logged(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 5]);
        $this->actAs('admin');

        $this->restock($riz, ['quantity' => 2])->assertCreated();
        $this->adjust($riz, ['direction' => 'remove', 'quantity' => 1, 'reason' => 'Casse'])->assertCreated();

        $actions = ActivityLog::where('restaurant_id', $this->restaurant->id)
            ->where('action', 'like', 'stock.%')
            ->pluck('action')
            ->all();

        sort($actions);

        $this->assertSame(['stock.adjusted', 'stock.restocked'], $actions);
    }
}
