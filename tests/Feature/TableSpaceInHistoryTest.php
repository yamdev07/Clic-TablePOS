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

class TableSpaceInHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private MenuItem $dish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->dish = MenuItem::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'price' => 1000,
        ]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => $role,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function makeTable(string $number, string $space): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => $number,
            'space' => $space,
            'capacity' => 4,
            'status' => 'occupied',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    private function servedOrder(Table $table): Order
    {
        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $table->id,
            'user_id' => User::factory()->create(['restaurant_id' => $this->restaurant->id])->id,
            'status' => 'served',
        ]);

        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'menu_item_id' => $this->dish->id,
            'item_name' => $this->dish->name,
            'quantity' => 1,
            'unit_price' => 1000,
            'total_price' => 1000,
            'kitchen_status' => 'served',
        ]);

        $order->recalculate();

        return $order->fresh();
    }

    private function payDirect(Order $order)
    {
        return $this->postJson("/api/orders/{$order->id}/payments", [
            'amount' => $order->fresh()->due_amount,
            'method' => 'cash',
            'receipt_confirmed' => true,
        ]);
    }

    public function test_a_single_payment_carries_the_table_space(): void
    {
        $this->actingAsRole('cashier');
        $order = $this->servedOrder($this->makeTable('3', 'Terrasse'));
        $this->payDirect($order)->assertCreated();

        $row = $this->getJson('/api/payments')->assertOk()->json('data.0');

        $this->assertSame('3', $row['table_number']);
        $this->assertSame('Terrasse', $row['table_space']);
        $this->assertSame('Terrasse', $row['orders'][0]['table_space']);
    }

    public function test_a_collection_request_carries_the_table_space(): void
    {
        $table = $this->makeTable('4', 'Jardin');
        $order = $this->servedOrder($table);

        $this->actingAsRole('waiter');
        $this->postJson('/api/collection-requests', [
            'order_ids' => [$order->id],
            'method' => 'cash',
        ])->assertCreated()
            ->assertJsonPath('table.number', '4')
            ->assertJsonPath('table.space', 'Jardin');
    }

    public function test_a_grouped_payment_carries_the_table_space(): void
    {
        $table = $this->makeTable('2', 'Terrasse');
        $a = $this->servedOrder($table);
        $b = $this->servedOrder($table);

        $this->actingAsRole('waiter');
        $id = $this->postJson('/api/collection-requests', [
            'order_ids' => [$a->id, $b->id],
            'method' => 'cash',
        ])->assertCreated()->json('id');

        $this->actingAsRole('cashier');
        $this->postJson("/api/collection-requests/{$id}/validate", ['receipt_confirmed' => true])->assertOk();

        $row = $this->getJson('/api/payments')->assertOk()->json('data.0');

        $this->assertTrue($row['is_group']);
        $this->assertSame('Terrasse', $row['table_space']);
        foreach ($row['orders'] as $line) {
            $this->assertSame('Terrasse', $line['table_space']);
        }
    }

    public function test_the_space_stays_readable_after_the_table_is_archived(): void
    {
        $table = $this->makeTable('5', 'Terrasse');
        $this->actingAsRole('cashier');
        $this->payDirect($this->servedOrder($table))->assertCreated();

        $this->actingAsRole('admin');
        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $this->actingAsRole('cashier');
        $row = $this->getJson('/api/payments')->assertOk()->json('data.0');

        $this->assertSame('5', $row['table_number']);
        $this->assertSame('Terrasse', $row['table_space']);
    }
}
