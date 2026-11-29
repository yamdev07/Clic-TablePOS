<?php

namespace Tests\Feature;

use App\Events\CashUpdated;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierScreenDataTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Table $table;

    private User $waiter;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->table = Table::factory()->create(['restaurant_id' => $this->restaurant->id, 'status' => 'occupied']);
        $this->waiter = User::factory()->create(['restaurant_id' => $this->restaurant->id, 'role' => 'waiter']);
        $this->cashier = User::factory()->create(['restaurant_id' => $this->restaurant->id, 'role' => 'cashier']);
    }

    private function makeOrder(string $status, int $unitPrice = 5000, bool $sent = true): Order
    {
        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $this->table->id,
            'type' => 'dine_in',
            'user_id' => $this->waiter->id,
            'status' => $status,
            'confirmed_at' => $sent ? now() : null,
        ]);

        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'menu_item_id' => MenuItem::factory()->create(['restaurant_id' => $this->restaurant->id])->id,
            'item_name' => 'Plat',
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice,
            'kitchen_status' => 'pending',
        ]);

        $order->recalculate();

        return $order->fresh();
    }

    private function payByCard(Order $order): void
    {
        $this->postJson("/api/orders/{$order->id}/payments", [
            'amount' => $order->due_amount,
            'method' => 'card',
            'receipt_confirmed' => true,
        ])->assertCreated();
    }

    public function test_the_orders_list_can_be_filtered_by_status(): void
    {
        $served = $this->makeOrder('served');
        $ready = $this->makeOrder('ready');
        $this->makeOrder('cancelled');
        $this->makeOrder('open');
        Sanctum::actingAs($this->cashier);

        $ids = collect($this->getJson('/api/orders?status=served,ready')->assertOk()->json('data'))
            ->pluck('id')
            ->all();

        $this->assertEqualsCanonicalizing([$served->id, $ready->id], $ids);
    }

    public function test_an_unknown_status_filter_is_refused(): void
    {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/orders?status=served,bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_the_payment_history_exposes_the_table_the_waiter_and_the_order_date(): void
    {
        $order = $this->makeOrder('served');
        Sanctum::actingAs($this->cashier);
        $this->payByCard($order);

        $row = $this->getJson('/api/payments')->assertOk()->json('data.0');

        $this->assertSame((string) $this->table->number, (string) ($row['table_number'] ?? null));
        $this->assertSame($this->waiter->name, $row['waiter_name'] ?? null);
        $this->assertNotNull($row['order_created_at'] ?? null);
        $this->assertSame((string) $this->table->number, (string) ($row['orders'][0]['table_number'] ?? null));
    }

    public function test_the_cash_summary_exposes_the_sales_and_the_open_orders_of_the_day(): void
    {
        $served = $this->makeOrder('served', 5000);
        $open = $this->makeOrder('open', 3000);
        $cooking = $this->makeOrder('in_progress', 2000);
        $this->makeOrder('open', 1000, false); // brouillon : ni vente ni dette
        $this->makeOrder('cancelled', 4000);
        $paid = $this->makeOrder('served', 6000);

        Sanctum::actingAs($this->cashier);
        $this->payByCard($paid);

        $data = $this->getJson('/api/cash/summary')->assertOk()->json();

        $sales = collect([$served, $open, $cooking, $paid])->sum(fn ($o) => (int) $o->total);
        $due = collect([$served, $open, $cooking])->sum(fn ($o) => (int) $o->due_amount);

        $this->assertSame($sales, $data['sales_today'] ?? null);
        $this->assertSame(4, $data['orders_today_count'] ?? null);
        $this->assertSame(3, $data['open_orders_count'] ?? null);
        $this->assertSame($due, $data['open_orders_amount'] ?? null);
    }

    public function test_every_collection_and_payment_change_notifies_the_cash_screen(): void
    {
        Event::fake([CashUpdated::class]);
        $first = $this->makeOrder('served');
        $second = $this->makeOrder('served');

        Sanctum::actingAs($this->waiter);
        $requestId = $this->postJson('/api/collection-requests', [
            'order_ids' => [$first->id],
            'method' => 'cash',
        ])->assertCreated()->json('id');
        Event::assertDispatchedTimes(CashUpdated::class, 1);

        $this->deleteJson("/api/collection-requests/{$requestId}")->assertOk();
        Event::assertDispatchedTimes(CashUpdated::class, 2);

        $requestId = $this->postJson('/api/collection-requests', [
            'order_ids' => [$first->id],
            'method' => 'cash',
        ])->assertCreated()->json('id');
        Event::assertDispatchedTimes(CashUpdated::class, 3);

        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/collection-requests/{$requestId}/validate", ['receipt_confirmed' => true])->assertOk();
        Event::assertDispatchedTimes(CashUpdated::class, 4);

        $this->payByCard($second);
        Event::assertDispatchedTimes(CashUpdated::class, 5);
    }
}
