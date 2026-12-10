<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableSpaceInReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Table $table;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => 'admin',
        ]));

        $this->table = Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => '3',
            'space' => 'Terrasse',
            'capacity' => 4,
            'status' => 'occupied',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);

        $dish = MenuItem::factory()->create(['restaurant_id' => $this->restaurant->id, 'price' => 1000]);

        $this->order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $this->table->id,
            'user_id' => User::factory()->create(['restaurant_id' => $this->restaurant->id])->id,
            'status' => 'served',
        ]);

        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $this->order->id,
            'menu_item_id' => $dish->id,
            'item_name' => $dish->name,
            'quantity' => 1,
            'unit_price' => 1000,
            'total_price' => 1000,
            'kitchen_status' => 'served',
        ]);

        $this->order->recalculate();
        $this->order = $this->order->fresh();
    }

    private function pay(): void
    {
        $this->postJson("/api/orders/{$this->order->id}/payments", [
            'amount' => $this->order->fresh()->due_amount,
            'method' => 'cash',
            'receipt_confirmed' => true,
        ])->assertCreated();
    }

    public function test_the_receipt_carries_the_table_space(): void
    {
        $this->pay();

        $this->getJson("/api/orders/{$this->order->id}/receipt")
            ->assertOk()
            ->assertJsonPath('order.table.number', '3')
            ->assertJsonPath('order.table.space', 'Terrasse');
    }

    public function test_the_preview_carries_the_table_space(): void
    {
        $this->getJson("/api/orders/{$this->order->id}/receipt?preview=1")
            ->assertOk()
            ->assertJsonPath('order.table.space', 'Terrasse');
    }

    public function test_an_issued_receipt_keeps_its_space_after_the_table_is_archived(): void
    {
        $this->pay();
        $this->getJson("/api/orders/{$this->order->id}/receipt")->assertOk();

        $this->deleteJson("/api/tables/{$this->table->id}")->assertNoContent();

        $this->getJson("/api/orders/{$this->order->id}/receipt")
            ->assertOk()
            ->assertJsonPath('order.table.number', '3')
            ->assertJsonPath('order.table.space', 'Terrasse');
    }
}
