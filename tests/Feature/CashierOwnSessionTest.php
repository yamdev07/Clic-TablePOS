<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashierOwnSessionTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private $restaurant;

    private $awa;

    private $fatou;

    private $waiter;

    private CashSession $awaSession;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cash.require_open_session' => true]);

        $this->restaurant = $this->makeRestaurant();
        $this->awa = $this->makeUser($this->restaurant, 'cashier', 'Awa');
        $this->fatou = $this->makeUser($this->restaurant, 'cashier', 'Fatou');
        $this->waiter = $this->makeUser($this->restaurant, 'waiter');
        $this->awaSession = $this->openSessionFor($this->makeRegister($this->restaurant, 'Caisse 1'), $this->awa);
    }

    private function collect(string $method = 'cash')
    {
        $order = $this->makeServedOrder($this->restaurant, $this->waiter, 5000);
        $payload = ['amount' => 5000, 'method' => $method, 'receipt_confirmed' => true];

        if ($method === 'mobile_money') {
            $payload += ['operator' => 'mtn_momo', 'reference' => 'TX-'.Str::random(8)];
        }

        return $this->postJson("/api/orders/{$order->id}/payments", $payload);
    }

    public function test_a_cashier_without_her_own_session_cannot_collect_by_any_method(): void
    {
        Sanctum::actingAs($this->fatou);

        foreach (['cash', 'card', 'mobile_money'] as $method) {
            $this->collect($method)->assertStatus(422);
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_a_cashier_with_her_own_session_collects_by_any_method(): void
    {
        Sanctum::actingAs($this->awa);

        foreach (['cash', 'card', 'mobile_money'] as $method) {
            $this->collect($method)->assertCreated();
        }

        $this->assertSame($this->awaSession->id, Payment::where('method', 'cash')->first()->cash_session_id);
    }

    public function test_a_cashier_cannot_collect_any_more_after_closing_her_session(): void
    {
        Sanctum::actingAs($this->awa);
        $this->collect('cash')->assertCreated();

        $this->postJson("/api/cash/sessions/{$this->awaSession->id}/close", ['closing_balance' => 15000])->assertOk();

        $this->collect('cash')->assertStatus(422);
        $this->collect('card')->assertStatus(422);
        $this->assertSame(1, Payment::count());
    }

    public function test_another_cashier_takes_over_with_her_own_session(): void
    {
        Sanctum::actingAs($this->awa);
        $this->postJson("/api/cash/sessions/{$this->awaSession->id}/close", ['closing_balance' => 10000])->assertOk();

        $fatouSession = $this->openSessionFor($this->makeRegister($this->restaurant, 'Caisse 2'), $this->fatou);

        Sanctum::actingAs($this->fatou);
        $this->collect('cash')->assertCreated();

        $this->assertSame($fatouSession->id, Payment::first()->cash_session_id);
    }

    public function test_the_manager_keeps_the_usual_rule(): void
    {
        Sanctum::actingAs($this->makeUser($this->restaurant, 'manager'));

        $this->collect('cash')->assertCreated();

        $this->assertSame($this->awaSession->id, Payment::first()->cash_session_id);
    }

    public function test_nothing_changes_when_the_option_is_off(): void
    {
        config(['cash.require_open_session' => false]);
        Sanctum::actingAs($this->fatou);

        $this->collect('card')->assertCreated();
    }
}
