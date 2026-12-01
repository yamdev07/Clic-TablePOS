<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrdersEstimatedPrepTimeTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private User $waiter;

    private Table $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->waiter = User::factory()->create(['restaurant_id' => $this->restaurant->id, 'role' => 'waiter']);
        $this->table = Table::factory()->create(['restaurant_id' => $this->restaurant->id]);
        Sanctum::actingAs($this->waiter);
    }

    /** Chaque entrée : ['minutes' => int, 'out_of_stock' => bool]. */
    private function makeOrder(array $items): Order
    {
        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $this->table->id,
            'type' => 'dine_in',
            'user_id' => $this->waiter->id,
            'status' => 'in_progress',
        ]);

        foreach ($items as $i => $entry) {
            $dish = MenuItem::factory()->create([
                'restaurant_id' => $this->restaurant->id,
                'name' => 'Plat '.$i,
                'price' => 1000,
                'preparation_time' => $entry['minutes'],
            ]);

            $itemId = (string) Str::uuid();
            OrderItem::create([
                'id' => $itemId,
                'order_id' => $order->id,
                'menu_item_id' => $dish->id,
                'item_name' => 'Plat '.$i,
                'quantity' => 1,
                'unit_price' => 1000,
                'total_price' => 1000,
                'options_total' => 0,
                'kitchen_status' => 'pending',
            ]);

            if (! empty($entry['out_of_stock'])) {
                DB::table('order_items')->where('id', $itemId)->update(['out_of_stock_at' => now()]);
            }
        }

        return $order;
    }

    public function test_orders_list_exposes_the_estimated_prep_time(): void
    {
        $this->makeOrder([['minutes' => 25], ['minutes' => 5]]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.estimated_prep_time', 30);
    }

    public function test_out_of_stock_items_are_not_counted(): void
    {
        $this->makeOrder([['minutes' => 25], ['minutes' => 5, 'out_of_stock' => true]]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.estimated_prep_time', 25);
    }

    public function test_empty_order_has_zero_and_the_list_keeps_its_shape(): void
    {
        $this->makeOrder([]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('data.0.estimated_prep_time', 0)
            ->assertJsonPath('data.0.table.id', $this->table->id);
    }

    public function test_list_does_not_leak_the_menu_item_relation(): void
    {
        $this->makeOrder([['minutes' => 10]]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonMissingPath('data.0.items.0.menu_item');
    }
}
