<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentNumber;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use App\Models\ZReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ZReportTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Table $table;

    private MenuItem $dish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->table = Table::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'status' => 'occupied',
            'number' => '1',
        ]);
        $this->dish = MenuItem::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'price' => 1000,
        ]);
    }

    private function actingAsRole(string $role, ?Restaurant $restaurant = null): User
    {
        $user = User::factory()->create([
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'role' => $role,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function servedOrder(?Restaurant $restaurant = null, ?string $status = 'served'): Order
    {
        $restaurant ??= $this->restaurant;

        if ($restaurant->is($this->restaurant)) {
            $table = $this->table;
        } else {
            $table = Table::firstOrCreate(
                [
                    'restaurant_id' => $restaurant->id,
                    'number' => '9',
                ],
                [
                    'id' => (string) Str::uuid(),
                    'capacity' => 2,
                    'status' => 'occupied',
                    'qr_code' => 'test-'.$restaurant->id,
                ]
            );
        }

        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'user_id' => User::factory()->create(['restaurant_id' => $restaurant->id])->id,
            'status' => $status,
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

    private function pay(Order $order, array $overrides = [])
    {
        return $this->postJson("/api/orders/{$order->id}/payments", array_merge([
            'amount' => $order->fresh()->due_amount,
            'method' => 'cash',
            'receipt_confirmed' => true,
        ], $overrides));
    }
    private function close(array $payload = [])
    {
        return $this->postJson('/api/stats/z-report/close', $payload);
    }

    private function seedOperatorNumbers(): void
    {
        foreach (['mtn_momo' => '+22997000001', 'moov_money' => '+22996000002', 'celtiis_cash' => '+22995000003'] as $op => $phone) {
            PaymentNumber::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $this->restaurant->id,
                'operator' => $op,
                'phone_number' => $phone,
                'beneficiary_name' => 'Caisse',
                'is_active' => true,
            ]);
        }
    }

    public function test_only_admin_manager_and_cashier_can_see_the_z_report(): void
    {
        foreach (['waiter', 'kitchen'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/stats/z-report')->assertForbidden();
        }

        foreach (['cashier', 'manager', 'admin'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/stats/z-report')->assertOk();
        }
    }

    public function test_z_report_is_isolated_across_restaurants(): void
    {
        $this->actingAsRole('cashier');
        $orderA = $this->servedOrder();
        $this->pay($orderA)->assertCreated();

        $other = Restaurant::factory()->create();
        $this->actingAsRole('cashier', $other);
        $this->pay($this->servedOrder($other))->assertCreated();
        $this->pay($this->servedOrder($other))->assertCreated();

        $this->actingAsRole('cashier');
        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();

        $this->assertSame(1, $data['paid_orders']);
        $this->assertSame(1230, $data['total_revenue']);
    }

    public function test_z_report_counts_paid_orders_and_revenue_in_current_period(): void
    {
        $this->actingAsRole('cashier');

        $orderA = $this->servedOrder();
        $this->pay($orderA)->assertCreated();
        $orderB = $this->servedOrder();
        $this->pay($orderB)->assertCreated();

        $this->servedOrder();

        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();

        $this->assertSame(2, $data['paid_orders']);
        $this->assertSame(2460, $data['total_revenue']);
        $this->assertSame(2460, $data['total_paid']);
        $this->assertSame(0, $data['cancelled_orders']);
    }

    public function test_z_report_breaks_down_payment_methods_by_operator(): void
    {
        $this->seedOperatorNumbers();
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();
        $this->pay($this->servedOrder(), [
            'method' => 'mobile_money', 'operator' => 'mtn_momo', 'reference' => 'M1',
        ])->assertCreated();
        $this->pay($this->servedOrder(), [
            'method' => 'mobile_money', 'operator' => 'moov_money', 'reference' => 'M2',
        ])->assertCreated();
        $this->pay($this->servedOrder(), [
            'method' => 'mobile_money', 'operator' => 'celtiis_cash', 'reference' => 'M3',
        ])->assertCreated();

        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();
        $breakdown = collect($data['payment_breakdown'])->keyBy('key');

        $this->assertCount(5, $breakdown);
        $this->assertSame(0, $breakdown['card']['amount']);
        $this->assertSame(1230, $breakdown['cash']['amount']);
        $this->assertSame(1, $breakdown['cash']['count']);
        $this->assertSame('Espèces', $breakdown['cash']['label']);

        $this->assertSame(1230, $breakdown['mtn_momo']['amount']);
        $this->assertSame(1, $breakdown['mtn_momo']['count']);
        $this->assertSame('MTN MoMo', $breakdown['mtn_momo']['label']);

        $this->assertSame(1230, $breakdown['moov_money']['amount']);
        $this->assertSame(1, $breakdown['moov_money']['count']);

        $this->assertSame(1230, $breakdown['celtiis_cash']['amount']);
        $this->assertSame(1, $breakdown['celtiis_cash']['count']);
    }
public function test_z_report_carries_unclosed_payments_from_previous_close(): void
    {
        $cashier = $this->actingAsRole('cashier');

        $previousClosedAt = now('Africa/Porto-Novo')->subHours(2);
        $yesterdayDate = $previousClosedAt->copy()->subDay()->toDateString();

        \App\Models\ZReport::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'date' => $yesterdayDate,
            'sequence_number' => 1,
            'code' => 'Z-'.str_replace('-', '', $yesterdayDate).'-0001',
            'snapshot' => [],
            'closed_by' => $cashier->id,
            'closed_at' => $previousClosedAt->copy()->utc(),
        ]);

        // Deux commandes payées après la clôture précédente (et non encore clôturées)
        $this->pay($this->servedOrder())->assertCreated();
        $this->pay($this->servedOrder())->assertCreated();

        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();

        $this->assertSame(2, $data['paid_orders']);
        $this->assertSame(2460, $data['total_revenue']);
        $totalCount = collect($data['payment_breakdown'])->sum('count');
        $this->assertSame(2, $totalCount);
    }

    public function test_z_report_uses_local_timezone_for_sequence_code(): void
    {
        $this->travelTo(Carbon::parse('2026-11-20 23:30:00', 'UTC'));
        $this->actingAsRole('cashier');
        $order = $this->servedOrder();
        $this->pay($order)->assertCreated();

        $today = now('Africa/Porto-Novo');
        $data = $this->getJson("/api/stats/z-report?date={$today->toDateString()}")->assertOk()->json();
        $this->assertSame('Z-'.$today->format('Ymd').'-0001', $data['next_sequence_code']);
        $this->assertSame(1, $data['paid_orders']);
        $this->assertSame(1230, $data['total_revenue']);
    }

    public function test_z_report_ignores_cancelled_and_unpaid_orders_in_revenue(): void
    {
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();
        $cancelled = $this->servedOrder();
        $cancelled->update(['status' => 'cancelled']);
        $this->servedOrder(null, 'in_progress');

        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();

        $this->assertSame(1, $data['paid_orders']);
        $this->assertSame(1, $data['cancelled_orders']);
        $this->assertSame(1230, $data['total_revenue']);
    }
}
