<?php

namespace Tests\Concerns;

use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Order;
use App\Models\Restaurant;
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
}
