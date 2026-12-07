<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use App\Models\ZReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ZReportCloseTest extends TestCase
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

    private function servedOrder(?Restaurant $restaurant = null): Order
    {
        $restaurant ??= $this->restaurant;

        if ($restaurant->is($this->restaurant)) {
            $table = $this->table;
        } else {
            $table = Table::firstOrCreate(
                ['restaurant_id' => $restaurant->id, 'number' => '9'],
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
            'status' => 'served',
            'guest_count' => 2,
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

    public function test_only_admin_manager_and_cashier_can_close_the_z_report(): void
    {
        foreach (['waiter', 'kitchen'] as $role) {
            $this->actingAsRole($role);
            $this->close()->assertForbidden();
            $this->assertDatabaseCount('z_reports', 0);
        }

        foreach (['cashier', 'manager', 'admin'] as $role) {
            $this->actingAsRole($role);
            $this->close()->assertCreated();
            $this->assertDatabaseCount('z_reports', 1);
            ZReport::query()->delete();
        }
    }

    public function test_closing_creates_a_z_report_with_a_sequential_number(): void
    {
        $this->actingAsRole('cashier');

        $response = $this->close()->assertCreated();

        $today = now('Africa/Porto-Novo')->toDateString();
        $expectedCode = 'Z-'.now('Africa/Porto-Novo')->format('Ymd').'-0001';

        $response->assertJson([
            'sequence_number' => 1,
            'code' => $expectedCode,
            'date' => $today,
        ]);

        $this->assertDatabaseHas('z_reports', [
            'restaurant_id' => $this->restaurant->id,
            'date' => $today,
            'sequence_number' => 1,
            'code' => $expectedCode,
        ]);
    }

    public function test_a_second_close_on_the_same_day_is_refused_until_next_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 18:00:00', 'Africa/Porto-Novo'));
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();
        $first = $this->close()->assertCreated();

        // Impossible de clôturer une 2e fois le même jour
        $this->close()->assertStatus(422);
        $this->assertDatabaseCount('z_reports', 1);

        // Le lendemain, la nouvelle période peut être clôturée
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Africa/Porto-Novo'));
        $this->pay($this->servedOrder())->assertCreated();
        $second = $this->close()->assertCreated();

        $this->assertSame(1, $first->json('sequence_number'));
        $this->assertSame(1230, $first->json('snapshot.total_revenue'));

        $this->assertSame(1, $second->json('sequence_number'));
        $this->assertSame('Z-20261208-0001', $second->json('code'));
       $this->assertSame(2460, $second->json('snapshot.total_revenue'));
        $this->assertDatabaseCount('z_reports', 2);
    }

    public function test_a_z_report_snapshots_the_current_state(): void
    {
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();
        $this->pay($this->servedOrder())->assertCreated();
        $this->servedOrder();

        $response = $this->close()->assertCreated();

        $this->assertSame(2460, $response->json('snapshot.total_revenue'));
        $this->assertSame(2460, $response->json('snapshot.total_paid'));
        $this->assertSame(2, $response->json('snapshot.paid_orders'));
        $this->assertSame(1, $response->json('snapshot.unclosed_orders'));
        $this->assertSame(1230, $response->json('snapshot.unclosed_amount'));
        $this->assertSame(4, $response->json('snapshot.guests_count'));
        $this->assertIsArray($response->json('snapshot.payment_breakdown'));
    }

    public function test_get_z_report_returns_frozen_report_once_today_is_closed(): void
    {
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();
        $closed = $this->close()->assertCreated();

        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();

        $this->assertTrue($data['closed']);
        $this->assertSame($closed->json('code'), $data['sequence_code']);
        $this->assertSame(1230, $data['total_revenue']);
        $this->assertNotNull($data['closed_at']);
    }

    public function test_a_new_payment_after_close_goes_into_next_day_and_keeps_archive_frozen(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 18:00:00', 'Africa/Porto-Novo'));
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();
        $closedId = $this->close()->assertCreated()->json('id');

        // Nouveau paiement après clôture, le lendemain
        $this->travelTo(Carbon::parse('2026-12-08 11:00:00', 'Africa/Porto-Novo'));
        $this->pay($this->servedOrder())->assertCreated();

        // L'archive de la veille reste figée à 1230
        $archived = $this->getJson("/api/stats/z-report/closed/{$closedId}")->assertOk()->json();
        $this->assertSame(1230, $archived['snapshot']['total_revenue']);
        $this->assertSame(1, $archived['snapshot']['paid_orders']);

        // Le rapport d'aujourd'hui (2026-12-08) est ouvert et contient la nouvelle vente
        $current = $this->getJson('/api/stats/z-report')->assertOk()->json();
        $this->assertFalse($current['closed']);
      $this->assertSame(2460, $current['total_revenue']);
$this->assertSame(2, $current['paid_orders']);
    }

    public function test_sequence_number_restarts_at_one_on_new_date(): void
    {
        $this->actingAsRole('cashier');

        $yesterday = Carbon::parse('2026-12-06 18:00:00', 'Africa/Porto-Novo');
        $this->travelTo($yesterday);
        $first = $this->close(['date' => $yesterday->toDateString()])->assertCreated();
        $this->assertSame(1, $first->json('sequence_number'));

        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'Africa/Porto-Novo'));
        $second = $this->close()->assertCreated();
        $this->assertSame(1, $second->json('sequence_number'));
    }

    public function test_cash_counted_records_the_difference(): void
    {
        $this->actingAsRole('cashier');

        $this->pay($this->servedOrder())->assertCreated();

        $response = $this->close(['cash_counted' => 1000])->assertCreated();

        $this->assertSame(1000, $response->json('cash_counted'));
        $this->assertSame(-230, $response->json('cash_difference'));
    }

    public function test_closing_is_isolated_across_restaurants(): void
    {
        $this->actingAsRole('cashier');
        $this->close()->assertCreated();

        $other = Restaurant::factory()->create();
        $this->actingAsRole('cashier', $other);
        $this->close()->assertCreated();

        $this->assertSame(2, ZReport::count());
    }

    public function test_closing_a_past_date_works(): void
    {
        $this->actingAsRole('cashier');

        $yesterday = now('Africa/Porto-Novo')->subDay()->toDateString();
        $response = $this->close(['date' => $yesterday])->assertCreated();

        $this->assertSame($yesterday, $response->json('date'));
        $this->assertStringContainsString(
            now('Africa/Porto-Novo')->subDay()->format('Ymd'),
            $response->json('code')
        );
    }
}
