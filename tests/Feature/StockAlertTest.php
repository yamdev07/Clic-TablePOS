<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\StockAlert;
use App\Models\StockIngredient;
use App\Models\StockRecipeLine;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockAlertTest extends TestCase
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

    private function sync(StockIngredient $ingredient): void
    {
        app(StockService::class)->syncAlert($ingredient->fresh());
    }

    private function adjust(StockIngredient $ingredient, string $direction, float $quantity)
    {
        return $this->postJson("/api/stock/ingredients/{$ingredient->id}/adjust", [
            'direction' => $direction,
            'quantity' => $quantity,
            'reason' => 'Casse',
        ]);
    }

    private function restock(StockIngredient $ingredient, float $quantity)
    {
        return $this->postJson("/api/stock/ingredients/{$ingredient->id}/restock", ['quantity' => $quantity]);
    }

    private function payload(string $name, float $quantity, float $threshold): array
    {
        return ['name' => $name, 'unit' => 'kg', 'quantity' => $quantity, 'min_threshold' => $threshold];
    }

    private function openCount(StockIngredient $ingredient): int
    {
        return StockAlert::where('stock_ingredient_id', $ingredient->id)->whereNull('resolved_at')->count();
    }

    public function test_only_admin_and_manager_can_use_the_alerts(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 1, 'min_threshold' => 3]);
        $this->sync($riz);
        $alert = StockAlert::first();

        foreach (['waiter', 'kitchen', 'cashier'] as $role) {
            $this->actAs($role);

            $this->getJson('/api/stock/alerts')->assertForbidden();
            $this->postJson('/api/stock/alerts/read-all')->assertForbidden();
            $this->patchJson("/api/stock/alerts/{$alert->id}/read")->assertForbidden();
        }

        $this->assertFalse($alert->fresh()->is_read);

        $this->actAs('manager');
        $this->getJson('/api/stock/alerts')->assertOk();
    }

    public function test_a_new_ingredient_under_its_threshold_raises_an_alert(): void
    {
        $this->actAs('admin');

        $low = $this->postJson('/api/stock/ingredients', $this->payload('Riz', 3, 4))->assertCreated()->json('id');
        $out = $this->postJson('/api/stock/ingredients', $this->payload('Huile', 0, 5))->assertCreated()->json('id');
        $ok = $this->postJson('/api/stock/ingredients', $this->payload('Sel', 10, 2))->assertCreated()->json('id');

        $this->assertSame(2, StockAlert::count());

        $lowAlert = StockAlert::where('stock_ingredient_id', $low)->first();
        $this->assertSame('low', $lowAlert->status);
        $this->assertEquals(3, $lowAlert->remaining_quantity);
        $this->assertEquals(4, $lowAlert->min_threshold);
        $this->assertFalse($lowAlert->is_read);
        $this->assertNull($lowAlert->resolved_at);

        $this->assertSame('out', StockAlert::where('stock_ingredient_id', $out)->first()->status);
        $this->assertSame(0, StockAlert::where('stock_ingredient_id', $ok)->count());
    }

    public function test_an_alert_follows_the_stock_and_ends_with_a_restock(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 10, 'min_threshold' => 4]);
        $this->actAs('admin');

        $this->adjust($riz, 'remove', 7)->assertCreated();

        $alert = StockAlert::first();
        $this->assertSame('low', $alert->status);
        $this->assertEquals(3, $alert->remaining_quantity);
        $this->assertFalse($alert->is_read);

        $this->patchJson("/api/stock/alerts/{$alert->id}/read")->assertOk();

        $this->adjust($riz, 'remove', 1)->assertCreated();

        $alert->refresh();
        $this->assertSame('low', $alert->status);
        $this->assertEquals(2, $alert->remaining_quantity);
        $this->assertTrue($alert->is_read);
        $this->assertSame(1, StockAlert::count());

        $this->adjust($riz, 'remove', 2)->assertCreated();

        $alert->refresh();
        $this->assertSame('out', $alert->status);
        $this->assertEquals(0, $alert->remaining_quantity);
        $this->assertFalse($alert->is_read);
        $this->assertSame(1, StockAlert::count());

        $this->restock($riz, 10)->assertCreated();

        $this->assertNotNull($alert->fresh()->resolved_at);
        $this->assertSame(0, $this->openCount($riz));

        $this->adjust($riz, 'remove', 8)->assertCreated();

        $this->assertSame(2, StockAlert::count());
        $this->assertSame(1, $this->openCount($riz));
    }

    public function test_changing_the_threshold_raises_or_resolves_the_alert(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 5, 'min_threshold' => 2]);
        $this->actAs('manager');

        $this->assertSame(0, StockAlert::count());

        $this->putJson("/api/stock/ingredients/{$riz->id}", ['min_threshold' => 6])->assertOk();

        $this->assertSame(1, $this->openCount($riz));
        $this->assertSame('low', StockAlert::first()->status);

        $this->putJson("/api/stock/ingredients/{$riz->id}", ['min_threshold' => 1])->assertOk();

        $this->assertSame(0, $this->openCount($riz));
        $this->assertNotNull(StockAlert::first()->resolved_at);
    }

    public function test_the_list_is_filtered_and_counted(): void
    {
        $a = $this->ingredient(['name' => 'A', 'quantity' => 1, 'min_threshold' => 3]);
        $b = $this->ingredient(['name' => 'B', 'quantity' => 0, 'min_threshold' => 2]);
        $c = $this->ingredient(['name' => 'C', 'quantity' => 1, 'min_threshold' => 3]);
        $this->sync($a);
        $this->sync($b);
        $this->sync($c);
        $c->update(['quantity' => 10]);
        $this->sync($c);
        StockAlert::where('stock_ingredient_id', $b->id)->update(['is_read' => true]);
        $this->actAs('admin');

        $names = fn (array $data) => collect($data)->pluck('ingredient_name')->sort()->values()->all();

        $active = $this->getJson('/api/stock/alerts')->assertOk();
        $this->assertSame(['A', 'B'], $names($active->json('data')));
        $this->assertSame(['active' => 2, 'unread' => 1, 'resolved' => 1], $active->json('counts'));

        $this->assertSame(['A'], $names($this->getJson('/api/stock/alerts?status=unread')->json('data')));
        $this->assertSame(['C'], $names($this->getJson('/api/stock/alerts?status=resolved')->json('data')));

        $this->getJson('/api/stock/alerts?status=foo')->assertStatus(422)->assertJsonPath('errors.status.0', 'Filtre inconnu.');
    }

    public function test_the_messages_are_in_french_with_the_remaining_preparations(): void
    {
        $huile = $this->ingredient(['name' => 'Huile Végétale', 'unit' => 'L', 'quantity' => 3, 'min_threshold' => 5]);
        $thon = $this->ingredient(['name' => 'Thon', 'unit' => 'kg', 'quantity' => 0, 'min_threshold' => 3]);
        $bissap = $this->ingredient(['name' => 'Bissap', 'unit' => 'kg', 'quantity' => 1.5, 'min_threshold' => 2]);

        $dish = MenuItem::factory()->create(['restaurant_id' => $this->restaurant->id]);
        StockRecipeLine::create([
            'restaurant_id' => $this->restaurant->id,
            'menu_item_id' => $dish->id,
            'stock_ingredient_id' => $huile->id,
            'quantity' => 0.15,
        ]);

        foreach ([$huile, $thon, $bissap] as $ingredient) {
            $this->sync($ingredient);
        }

        $this->actAs('admin');

        $data = collect($this->getJson('/api/stock/alerts')->assertOk()->json('data'));

        $huileAlert = $data->firstWhere('ingredient_name', 'Huile Végétale');
        $this->assertSame(20, $huileAlert['preparations_left']);
        $this->assertSame(
            'Alerte stock bas – Huile Végétale : il reste 3 L en cuisine (20 préparations restantes). Pensez à planifier le ravitaillement.',
            $huileAlert['message']
        );

        $this->assertSame(
            'Rupture de stock – Thon : 0 kg disponible en cuisine. Ravitaillement urgent requis.',
            $data->firstWhere('ingredient_name', 'Thon')['message']
        );

        $bissapAlert = $data->firstWhere('ingredient_name', 'Bissap');
        $this->assertNull($bissapAlert['preparations_left']);
        $this->assertSame(
            'Alerte stock bas – Bissap : il reste 1,5 kg en cuisine. Pensez à planifier le ravitaillement.',
            $bissapAlert['message']
        );
    }

    public function test_alerts_can_be_marked_read_without_touching_another_restaurant(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 1, 'min_threshold' => 3]);
        $this->sync($riz);
        $alert = StockAlert::first();

        $foreignIngredient = $this->ingredient(['name' => 'Farine', 'quantity' => 0, 'min_threshold' => 3], Restaurant::factory()->create());
        $this->sync($foreignIngredient);
        $foreignAlert = StockAlert::where('stock_ingredient_id', $foreignIngredient->id)->first();

        $this->actAs('admin');

        $this->patchJson("/api/stock/alerts/{$foreignAlert->id}/read")->assertNotFound();
        $this->assertFalse($foreignAlert->fresh()->is_read);

        $this->patchJson("/api/stock/alerts/{$alert->id}/read")->assertOk();
        $this->assertTrue($alert->fresh()->is_read);

        $second = $this->ingredient(['name' => 'Huile', 'quantity' => 0, 'min_threshold' => 2]);
        $this->sync($second);

        $this->postJson('/api/stock/alerts/read-all')->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame(0, StockAlert::where('restaurant_id', $this->restaurant->id)->where('is_read', false)->count());
        $this->assertFalse($foreignAlert->fresh()->is_read);
    }

    public function test_archiving_an_ingredient_removes_its_alerts(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 1, 'min_threshold' => 3]);
        $this->sync($riz);
        $this->assertSame(1, StockAlert::count());
        $this->actAs('admin');

        $this->deleteJson("/api/stock/ingredients/{$riz->id}")->assertNoContent();

        $this->assertSame(0, StockAlert::count());
    }
}
