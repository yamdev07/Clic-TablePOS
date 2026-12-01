<?php

namespace Tests\Feature;

use App\Events\CashUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashSessionBroadcastTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_opening_a_session_tells_the_cash_screen(): void
    {
        Event::fake([CashUpdated::class]);
        $r = $this->makeRestaurant();
        $register = $this->makeRegister($r);
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $this->postJson('/api/cash/sessions/open', [
            'cash_register_id' => $register->id,
            'opening_balance' => 1000,
        ])->assertCreated();

        Event::assertDispatched(
            CashUpdated::class,
            fn ($e) => $e->restaurantId === $r->id && $e->reason === 'cash_session.opened'
        );
    }

    public function test_a_refused_opening_does_not_broadcast(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $register = $this->makeRegister($r);
        $this->openSessionFor($register, $cashier);
        Sanctum::actingAs($cashier);

        Event::fake([CashUpdated::class]);
        $this->postJson('/api/cash/sessions/open', [
            'cash_register_id' => $register->id,
            'opening_balance' => 1000,
        ])->assertStatus(422);

        Event::assertNotDispatched(CashUpdated::class);
    }

    public function test_closing_a_session_and_moving_cash_tell_the_cash_screen(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $session = $this->openSessionFor($this->makeRegister($r), $cashier, 10000);
        Sanctum::actingAs($cashier);

        Event::fake([CashUpdated::class]);

        $this->postJson("/api/cash/sessions/{$session->id}/movements", [
            'type' => 'in', 'amount' => 500, 'reason' => 'Appoint',
        ])->assertCreated();
        Event::assertDispatched(CashUpdated::class, fn ($e) => $e->reason === 'cash_session.movement');

        $this->postJson("/api/cash/sessions/{$session->id}/close", ['closing_balance' => 10500])->assertOk();
        Event::assertDispatched(CashUpdated::class, fn ($e) => $e->reason === 'cash_session.closed');
    }

    public function test_creating_a_register_tells_the_cash_screen(): void
    {
        Event::fake([CashUpdated::class]);
        $r = $this->makeRestaurant();
        Sanctum::actingAs($this->makeUser($r, 'manager'));

        $this->postJson('/api/cash/registers', ['name' => 'Caisse VIP'])->assertCreated();

        Event::assertDispatched(
            CashUpdated::class,
            fn ($e) => $e->restaurantId === $r->id && $e->reason === 'cash_register.changed'
        );
    }
}
