<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class RestaurantBillingTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function orderWithOneDish(Restaurant $r, User $user, string $type, int $amount = 10000): Order
    {
        $dish = MenuItem::factory()->create(['restaurant_id' => $r->id, 'price' => $amount]);
        $order = Order::create([
            'restaurant_id' => $r->id,
            'table_id' => $type === 'dine_in' ? $this->makeTable($r)->id : null,
            'user_id' => $user->id,
            'type' => $type,
            'status' => 'open',
        ]);
        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'menu_item_id' => $dish->id,
            'item_name' => 'Plat',
            'quantity' => 1,
            'unit_price' => $amount,
            'total_price' => $amount,
            'options_total' => 0,
            'kitchen_status' => 'pending',
        ]);

        return $order;
    }

    public function test_every_role_can_read_the_billing_settings(): void
    {
        $r = $this->makeRestaurant(['settings' => ['tax_enabled' => false, 'service_charge_enabled' => true]]);

        foreach (['admin', 'manager', 'cashier', 'waiter', 'kitchen'] as $role) {
            Sanctum::actingAs($this->makeUser($r, $role));

            $this->getJson('/api/restaurant/billing')
                ->assertOk()
                ->assertExactJson([
                    'tax_enabled' => false,
                    'tax_rate' => 18,
                    'service_charge_enabled' => true,
                    'service_charge_rate' => 5,
                ]);
        }
    }

    public function test_both_are_enabled_by_default(): void
    {
        $r = $this->makeRestaurant(['settings' => []]);
        Sanctum::actingAs($this->makeUser($r, 'waiter'));

        $this->getJson('/api/restaurant/billing')
            ->assertOk()
            ->assertJsonPath('tax_enabled', true)
            ->assertJsonPath('service_charge_enabled', true);
    }

    public function test_each_restaurant_sees_its_own_settings(): void
    {
        $a = $this->makeRestaurant(['settings' => ['tax_enabled' => false, 'service_charge_enabled' => false]]);
        $b = $this->makeRestaurant(['settings' => ['tax_enabled' => true, 'service_charge_enabled' => true]]);

        Sanctum::actingAs($this->makeUser($a, 'waiter'));
        $this->getJson('/api/restaurant/billing')->assertJsonPath('tax_enabled', false);

        Sanctum::actingAs($this->makeUser($b, 'waiter'));
        $this->getJson('/api/restaurant/billing')->assertJsonPath('tax_enabled', true);
    }

    public function test_enabled_rates_match_the_order_computation_for_table_and_takeaway(): void
    {
        $r = $this->makeRestaurant(['settings' => ['tax_enabled' => true, 'service_charge_enabled' => true]]);
        $user = $this->makeUser($r, 'waiter');

        foreach (['dine_in', 'takeaway'] as $type) {
            $order = $this->orderWithOneDish($r, $user, $type);
            $order->recalculate();
            $order->refresh();

            $this->assertSame(intdiv(10000 * Restaurant::TAX_RATE, 100), (int) $order->tax, $type);
            $this->assertSame(intdiv(10000 * Restaurant::SERVICE_CHARGE_RATE, 100), (int) $order->service_charge, $type);
            $this->assertSame(12300, (int) $order->total, $type);
        }
    }

    public function test_disabled_settings_remove_tax_and_service_on_table_and_takeaway_orders(): void
    {
        $r = $this->makeRestaurant(['settings' => ['tax_enabled' => false, 'service_charge_enabled' => false]]);
        $user = $this->makeUser($r, 'waiter');

        foreach (['dine_in', 'takeaway'] as $type) {
            $order = $this->orderWithOneDish($r, $user, $type);
            $order->recalculate();
            $order->refresh();

            $this->assertSame(0, (int) $order->tax, $type);
            $this->assertSame(0, (int) $order->service_charge, $type);
            $this->assertSame(10000, (int) $order->total, $type);
        }
    }
}
