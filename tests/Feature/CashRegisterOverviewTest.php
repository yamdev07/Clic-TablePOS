<?php

namespace Tests\Feature;

use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashRegisterOverviewTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_only_admin_manager_and_cashier_can_list_registers(): void
    {
        $r = $this->makeRestaurant();
        $this->makeRegister($r);

        foreach (['admin', 'manager', 'cashier'] as $role) {
            Sanctum::actingAs($this->makeUser($r, $role));
            $this->getJson('/api/cash/registers')->assertOk()->assertJsonCount(1, 'data');
        }

        foreach (['waiter', 'kitchen'] as $role) {
            Sanctum::actingAs($this->makeUser($r, $role));
            $this->getJson('/api/cash/registers')->assertForbidden();
        }
    }

    public function test_closed_register_has_no_open_session(): void
    {
        $r = $this->makeRestaurant();
        $this->makeRegister($r, 'Caisse Principale', 'Accueil');
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $this->getJson('/api/cash/registers')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'CAISSE-01')
            ->assertJsonPath('data.0.location', 'Accueil')
            ->assertJsonPath('data.0.open_session', null);
    }

    public function test_open_session_exposes_its_totals(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier', 'Marie Caissière');
        $waiter = $this->makeUser($r, 'waiter');
        $register = $this->makeRegister($r, 'Caisse Principale');
        $session = $this->openSessionFor($register, $cashier, 50000);

        $order = $this->makeServedOrder($r, $waiter, 20000);
        Payment::create([
            'order_id' => $order->id,
            'user_id' => $cashier->id,
            'amount' => 20000,
            'method' => 'cash',
            'status' => 'completed',
            'cash_session_id' => $session->id,
        ]);
        CashMovement::create(['cash_session_id' => $session->id, 'type' => 'in', 'amount' => 5000, 'reason' => 'Appoint', 'created_by' => $cashier->id]);
        CashMovement::create(['cash_session_id' => $session->id, 'type' => 'out', 'amount' => 1000, 'reason' => 'Achat', 'created_by' => $cashier->id]);

        Sanctum::actingAs($cashier);
        $this->getJson('/api/cash/registers')
            ->assertOk()
            ->assertJsonPath('data.0.open_session.id', $session->id)
            ->assertJsonPath('data.0.open_session.code', $session->code)
            ->assertJsonPath('data.0.open_session.opening_balance', 50000)
            ->assertJsonPath('data.0.open_session.cash_collected', 20000)
            ->assertJsonPath('data.0.open_session.movements_in', 5000)
            ->assertJsonPath('data.0.open_session.movements_out', 1000)
            ->assertJsonPath('data.0.open_session.expected_balance', 74000)
            ->assertJsonPath('data.0.open_session.opened_by.name', 'Marie Caissière');
    }

    public function test_registers_of_other_restaurants_are_not_listed(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();
        $this->makeRegister($b, 'Autre');
        Sanctum::actingAs($this->makeUser($a, 'manager'));

        $this->getJson('/api/cash/registers')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_location_can_be_updated_by_manager(): void
    {
        $r = $this->makeRestaurant();
        $register = $this->makeRegister($r);
        Sanctum::actingAs($this->makeUser($r, 'manager'));

        $this->patchJson("/api/cash/registers/{$register->id}", ['location' => 'Salle principale'])
            ->assertOk()
            ->assertJsonPath('location', 'Salle principale');
    }

    public function test_register_sessions_are_listed_most_recent_first(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier', 'Marie');
        $register = $this->makeRegister($r);

        $closed = CashSession::create([
            'cash_register_id' => $register->id,
            'status' => 'closed',
            'opening_balance' => 30000,
            'opened_by' => $cashier->id,
            'opened_at' => Carbon::now()->subDay(),
            'expected_balance' => 30000,
            'closing_balance' => 29000,
            'difference' => -1000,
            'closed_by' => $cashier->id,
            'closed_at' => Carbon::now()->subDay()->addHours(8),
        ]);
        $open = $this->openSessionFor($register, $cashier, 10000);

        Sanctum::actingAs($cashier);
        $this->getJson("/api/cash/registers/{$register->id}/sessions")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $open->id)
            ->assertJsonPath('data.0.status', 'open')
            ->assertJsonPath('data.0.expected_balance', 10000)
            ->assertJsonPath('data.0.closing_balance', null)
            ->assertJsonPath('data.1.id', $closed->id)
            ->assertJsonPath('data.1.difference', -1000)
            ->assertJsonPath('data.1.closed_by.name', 'Marie')
            ->assertJsonPath('data.1.opened_by.name', 'Marie');
    }

    public function test_register_sessions_roles_and_isolation(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();
        $registerA = $this->makeRegister($a);
        $registerB = $this->makeRegister($b);

        Sanctum::actingAs($this->makeUser($a, 'waiter'));
        $this->getJson("/api/cash/registers/{$registerA->id}/sessions")->assertForbidden();

        Sanctum::actingAs($this->makeUser($a, 'cashier'));
        $this->getJson("/api/cash/registers/{$registerB->id}/sessions")->assertNotFound();
    }
}
