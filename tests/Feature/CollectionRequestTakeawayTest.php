<?php

namespace Tests\Feature;

use App\Models\CollectionRequest;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CollectionRequestTakeawayTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function takeawayOrder(Restaurant $r, User $waiter, int $due = 3000): Order
    {
        $order = Order::create([
            'restaurant_id' => $r->id,
            'table_id' => null,
            'user_id' => $waiter->id,
            'status' => 'served',
            'type' => 'takeaway',
            'subtotal' => $due,
            'tax' => 0,
            'service_charge' => 0,
            'total' => $due,
            'paid_amount' => 0,
            'due_amount' => $due,
        ]);

        $menuItem = MenuItem::firstOrCreate(
            ['restaurant_id' => $r->id, 'name' => 'Plat emporter test'],
            [
                'id' => (string) Str::uuid(),
                'price' => $due,
                'is_available' => true,
            ]
        );

        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'menu_item_id' => $menuItem->id,
            'item_name' => $menuItem->name,
            'quantity' => 1,
            'unit_price' => $due,
            'total_price' => $due,
            'kitchen_status' => 'served',
        ]);

        $order->recalculate();

        return $order->fresh();
    }

    public function test_a_takeaway_order_can_be_requested_for_collection(): void
    {
        $r = $this->makeRestaurant();
        $waiter = $this->makeUser($r, 'waiter');
        $order = $this->takeawayOrder($r, $waiter);

        Sanctum::actingAs($waiter);
        foreach (['cash', 'card'] as $method) {
            $this->postJson('/api/collection-requests', ['order_ids' => [$order->id], 'method' => $method])
                ->assertCreated()
                ->assertJsonPath('table', null)
                ->assertJsonPath('status', 'pending');

            $this->deleteJson('/api/collection-requests/'.CollectionRequest::latest('created_at')->value('id'))->assertOk();
        }
    }

    public function test_a_takeaway_request_can_be_validated_by_card(): void
    {
        $r = $this->makeRestaurant();
        $waiter = $this->makeUser($r, 'waiter');
        $cashier = $this->makeUser($r, 'cashier');
        $order = $this->takeawayOrder($r, $waiter);

        Sanctum::actingAs($waiter);
        $id = $this->postJson('/api/collection-requests', ['order_ids' => [$order->id], 'method' => 'card'])
            ->assertCreated()->json('id');

        Sanctum::actingAs($cashier);
        $this->postJson("/api/collection-requests/{$id}/validate", ['receipt_confirmed' => true])->assertOk();

        $this->assertSame('card', Payment::where('order_id', $order->id)->value('method'));
        $this->assertSame('paid', $order->fresh()->status);
    }
}
