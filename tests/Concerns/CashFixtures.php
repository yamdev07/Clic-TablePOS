<?php

namespace Tests\Concerns;

use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;

trait CashFixtures
{
    protected function makeRestaurant(array $attributes = []): Restaurant
    {
        return Restaurant::factory()->create($attributes);
    }

    protected function makeUser(Restaurant $restaurant, string $role, ?string $name = null): User
    {
        return User::factory()->create([
            'restaurant_id' => $restaurant->id,
            'role' => $role,
            'name' => $name ?? 'Test '.$role,
        ]);
    }

    protected function makeTable(Restaurant $restaurant): Table
    {
        return Table::factory()->create(['restaurant_id' => $restaurant->id]);
    }

    protected function makeRegister(Restaurant $restaurant, string $name = 'Caisse', ?string $location = null): CashRegister
    {
        return CashRegister::create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'location' => $location,
            'is_active' => true,
        ]);
    }

    protected function openSessionFor(CashRegister $register, User $user, int $opening = 10000): CashSession
    {
        return CashSession::create([
            'cash_register_id' => $register->id,
            'status' => 'open',
            'opening_balance' => $opening,
            'opened_by' => $user->id,
            'opened_at' => now(),
        ]);
    }

    protected function makeServedOrder(Restaurant $restaurant, User $waiter, int $due = 5000): Order
    {
        return Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $this->makeTable($restaurant)->id,
            'user_id' => $waiter->id,
            'status' => 'served',
            'type' => 'dine_in',
            'subtotal' => $due,
            'tax' => 0,
            'service_charge' => 0,
            'total' => $due,
            'paid_amount' => 0,
            'due_amount' => $due,
        ]);
    }

    /** Commande payée aujourd'hui en espèces : HT 8 000, TVA 1 440, service 400, TTC 9 840. */
    protected function makePaidCashOrder(Restaurant $restaurant, User $waiter, User $cashier, ?CashSession $session = null): Order
    {
        $order = Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $this->makeTable($restaurant)->id,
            'user_id' => $waiter->id,
            'status' => 'paid',
            'type' => 'dine_in',
            'guest_count' => 2,
            'subtotal' => 8000,
            'tax' => 1440,
            'service_charge' => 400,
            'total' => 9840,
            'paid_amount' => 9840,
            'due_amount' => 0,
            'completed_at' => now(),
        ]);

        Payment::create([
            'order_id' => $order->id,
            'user_id' => $cashier->id,
            'amount' => 9840,
            'method' => 'cash',
            'status' => 'completed',
            'cash_session_id' => $session?->id,
        ]);

        return $order;
    }
}
