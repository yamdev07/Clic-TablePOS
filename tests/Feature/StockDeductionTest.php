<?php

namespace Tests\Feature;

use App\Events\KitchenOrderUpdated;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Models\StockRecipeLine;
use App\Models\Table;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockDeductionTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Table $table;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([KitchenOrderUpdated::class]);

        $this->restaurant = Restaurant::factory()->create();
        $this->table = Table::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'status' => 'occupied',
        ]);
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

    private function ingredient(string $name, float $quantity, string $unit = 'kg', ?Restaurant $restaurant = null): StockIngredient
    {
        return StockIngredient::factory()->create([
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'name' => $name,
            'unit' => $unit,
            'quantity' => $quantity,
            'min_threshold' => 1,
        ]);
    }

    private function dish(array $recipe = []): MenuItem
    {
        $dish = MenuItem::factory()->create(['restaurant_id' => $this->restaurant->id]);

        foreach ($recipe as [$ingredient, $quantity]) {
            StockRecipeLine::create([
                'restaurant_id' => $this->restaurant->id,
                'menu_item_id' => $dish->id,
                'stock_ingredient_id' => $ingredient->id,
                'quantity' => $quantity,
            ]);
        }

        return $dish;
    }

    /** Une commande en attente de préparation : une ligne [plat, quantité, en rupture ?] par plat. */
    private function order(array $specs): Order
    {
        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $this->table->id,
            'user_id' => User::factory()->create(['restaurant_id' => $this->restaurant->id])->id,
            'status' => 'in_progress',
        ]);

        foreach ($specs as $spec) {
            [$dish, $quantity] = $spec;

            $order->items()->create([
                'menu_item_id' => $dish->id,
                'item_name' => $dish->name,
                'quantity' => $quantity,
                'unit_price' => 1000,
                'total_price' => 1000 * $quantity,
                'kitchen_status' => 'pending',
                'out_of_stock_at' => ($spec[2] ?? false) ? now() : null,
            ]);
        }

        return $order;
    }

    private function start(Order $order)
    {
        return $this->patchJson("/api/kitchen/orders/{$order->id}/cooking");
    }

    public function test_starting_the_cooking_deducts_the_ingredients_of_each_recipe(): void
    {
        $riz = $this->ingredient('Riz', 10);
        $huile = $this->ingredient('Huile', 3, 'L');
        $yassa = $this->dish([[$riz, 0.35], [$huile, 0.1]]);
        $boisson = $this->dish();
        $order = $this->order([[$yassa, 2], [$boisson, 1]]);
        $this->actAs('kitchen');

        $this->start($order)->assertOk();

        $this->assertEquals(9.3, $riz->fresh()->quantity);
        $this->assertEquals(2.8, $huile->fresh()->quantity);

        $movement = StockMovement::where('stock_ingredient_id', $riz->id)->first();
        $this->assertSame('kitchen', $movement->type);
        $this->assertEquals(-0.7, $movement->delta);
        $this->assertEquals(10, $movement->quantity_before);
        $this->assertEquals(9.3, $movement->quantity_after);
        $this->assertSame($order->id, $movement->order_id);
        $this->assertSame($order->order_number, $movement->order_number);
        $this->assertSame('kitchen', $movement->performed_by_role);

        $this->assertSame(2, StockMovement::count());
        $this->assertNotNull($order->fresh()->stock_deducted_at);
    }

    public function test_an_order_is_deducted_only_once(): void
    {
        $riz = $this->ingredient('Riz', 10);
        $dish = $this->dish([[$riz, 1]]);
        $order = $this->order([[$dish, 2]]);
        $user = $this->actAs('kitchen');

        $this->start($order)->assertOk();
        $this->assertEquals(8, $riz->fresh()->quantity);

        $again = app(StockService::class)->deductForOrder($order->fresh(), $user);

        $this->assertCount(0, $again);
        $this->assertEquals(8, $riz->fresh()->quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_dishes_reported_out_of_stock_on_the_order_are_left_out(): void
    {
        $riz = $this->ingredient('Riz', 10);
        $dish = $this->dish([[$riz, 1]]);
        $order = $this->order([[$dish, 2], [$dish, 3, true]]);
        $this->actAs('kitchen');

        $this->start($order)->assertOk();

        $this->assertEquals(8, $riz->fresh()->quantity);
    }

    public function test_the_stock_never_goes_below_zero_and_the_kitchen_is_not_blocked(): void
    {
        $riz = $this->ingredient('Riz', 1);
        $dish = $this->dish([[$riz, 1]]);
        $order = $this->order([[$dish, 3]]);
        $this->actAs('kitchen');

        $this->start($order)->assertOk();

        $this->assertEquals(0, $riz->fresh()->quantity);

        $movement = StockMovement::first();
        $this->assertEquals(-1, $movement->delta);
        $this->assertEquals(0, $movement->quantity_after);
        $this->assertSame('in_progress', $order->fresh()->status);
    }

    public function test_a_dish_without_recipe_changes_nothing(): void
    {
        $riz = $this->ingredient('Riz', 10);
        $order = $this->order([[$this->dish(), 2]]);
        $this->actAs('kitchen');

        $this->start($order)->assertOk();

        $this->assertEquals(10, $riz->fresh()->quantity);
        $this->assertSame(0, StockMovement::count());
        $this->assertNotNull($order->fresh()->stock_deducted_at);
    }

    public function test_a_stock_failure_never_blocks_the_kitchen(): void
    {
        $this->mock(StockService::class, function ($mock) {
            $mock->shouldReceive('deductForOrder')->once()->andThrow(new \RuntimeException('panne de stock'));
        });

        $order = $this->order([[$this->dish(), 1]]);
        $this->actAs('kitchen');

        $this->start($order)->assertOk()->assertJsonPath('success', true);

        $this->assertSame('in_progress', $order->fresh()->status);
        $this->assertSame('cooking', $order->items()->first()->kitchen_status);
        $this->assertNull($order->fresh()->stock_deducted_at);
    }

    public function test_the_stock_of_another_restaurant_is_never_touched(): void
    {
        $other = Restaurant::factory()->create();
        $foreign = $this->ingredient('Riz', 10, 'kg', $other);
        $dish = $this->dish();
        StockRecipeLine::create([
            'restaurant_id' => $this->restaurant->id,
            'menu_item_id' => $dish->id,
            'stock_ingredient_id' => $foreign->id,
            'quantity' => 1,
        ]);
        $order = $this->order([[$dish, 2]]);
        $this->actAs('kitchen');

        $this->start($order)->assertOk();

        $this->assertEquals(10, $foreign->fresh()->quantity);
        $this->assertSame(0, StockMovement::count());
    }
}
