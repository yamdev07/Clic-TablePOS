<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CardPaymentTest extends TestCase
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

    private function servedOrder(int $unitPrice = 5000): Order
    {
        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $this->table->id,
            'type' => 'dine_in',
            'user_id' => $this->waiter->id,
            'status' => 'served',
            'confirmed_at' => now(),
        ]);

        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'menu_item_id' => MenuItem::factory()->create(['restaurant_id' => $this->restaurant->id])->id,
            'item_name' => 'Plat',
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice,
            'kitchen_status' => 'served',
        ]);

        $order->recalculate();

        return $order->fresh();
    }

    private function payment(Order $order, int $amount, string $method): Payment
    {
        return Payment::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'method' => $method,
            'status' => 'completed',
        ]);
    }

    public function test_the_cashier_can_collect_an_order_by_card(): void
    {
        $order = $this->servedOrder();
        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/orders/{$order->id}/payments", [
            'amount' => $order->due_amount,
            'method' => 'card',
            'receipt_confirmed' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('method', 'card')
            ->assertJsonPath('operator', null);

        $fresh = $order->fresh();
        $this->assertSame(0, (int) $fresh->due_amount);
        $this->assertSame('paid', $fresh->status);
    }

    public function test_a_card_payment_cannot_exceed_the_amount_due(): void
    {
        $order = $this->servedOrder();
        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/orders/{$order->id}/payments", [
            'amount' => $order->due_amount + 1000,
            'method' => 'card',
            'receipt_confirmed' => true,
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Le montant dépasse le montant dû');

        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
    }

    public function test_the_history_can_be_filtered_by_card(): void
    {
        $this->payment($this->servedOrder(), 1000, 'card');
        $this->payment($this->servedOrder(), 1500, 'cash');
        Sanctum::actingAs($this->cashier);

        $rows = $this->getJson('/api/payments?method=card')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('card', $rows[0]['method']);

        $this->getJson('/api/payments?method=card&operator=mtn_momo')
            ->assertStatus(422)
            ->assertJsonValidationErrors('operator');
    }

    public function test_the_cash_summary_splits_the_collected_amount_by_card(): void
    {
        $this->payment($this->servedOrder(), 2000, 'card');
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/cash/summary')
            ->assertOk()
            ->assertJsonPath('collected_today', 2000)
            ->assertJsonPath('collected_by_method.card', 2000);
    }

    public function test_the_z_report_counts_card_payments_in_its_breakdown(): void
    {
        $this->payment($this->servedOrder(), 2000, 'card');
        Sanctum::actingAs($this->cashier);

        $report = $this->getJson('/api/stats/z-report')->assertOk()->json();
        $card = collect($report['payment_breakdown'])->firstWhere('key', 'card');

        $this->assertNotNull($card);
        $this->assertSame(2000, $card['amount']);
        $this->assertSame(1, $card['count']);
        $this->assertSame(2000, $report['total_paid']);
    }

    public function test_a_card_collection_request_records_the_card_payment_and_its_terminal_reference(): void
    {
        $order = $this->servedOrder();

        Sanctum::actingAs($this->waiter);
        $requestId = $this->postJson('/api/collection-requests', [
            'order_ids' => [$order->id],
            'method' => 'card',
        ])->assertCreated()->json('id');

        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/collection-requests/{$requestId}/validate", [
            'receipt_confirmed' => true,
            'reference' => 'TPE-4821',
        ])->assertOk();

        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('card', $payment->method);
        $this->assertNull($payment->operator);
        $this->assertSame('TPE-4821', $payment->reference);
        $this->assertSame('paid', $order->fresh()->status);
    }
}
