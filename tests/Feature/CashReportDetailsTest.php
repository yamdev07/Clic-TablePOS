<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashReportDetailsTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_session_report_lists_its_cash_payments(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier', 'Marie Caissière');
        $waiter = $this->makeUser($r, 'waiter');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse Principale'), $cashier, 50000);
        $order = $this->makePaidCashOrder($r, $waiter, $cashier, $session);

        Sanctum::actingAs($cashier);
        $this->getJson("/api/cash/sessions/{$session->id}/report")
            ->assertOk()
            ->assertJsonCount(1, 'cash_payments')
            ->assertJsonPath('cash_payments.0.order_number', $order->order_number)
            ->assertJsonPath('cash_payments.0.table_number', $order->table->number)
            ->assertJsonPath('cash_payments.0.amount', 9840)
            ->assertJsonPath('cash_payments.0.cashier', 'Marie Caissière');
    }

    public function test_payments_history_shows_the_credited_register_for_cash_only(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $waiter = $this->makeUser($r, 'waiter');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse Principale'), $cashier, 50000);
        $order = $this->makePaidCashOrder($r, $waiter, $cashier, $session);

        Payment::create([
            'order_id' => $order->id,
            'user_id' => $cashier->id,
            'amount' => 100,
            'method' => 'mobile_money',
            'operator' => 'mtn_momo',
            'reference' => 'TX-1',
            'status' => 'completed',
        ]);

        Sanctum::actingAs($cashier);
        $rows = collect($this->getJson('/api/payments')->assertOk()->json('data'));

        $cash = $rows->firstWhere('method', 'cash');
        $this->assertSame($session->code, $cash['cash_session']['code']);
        $this->assertSame('Caisse Principale', $cash['cash_session']['register_name']);

        $this->assertNull($rows->firstWhere('method', 'mobile_money')['cash_session']);
    }
}
