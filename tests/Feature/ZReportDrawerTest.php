<?php

namespace Tests\Feature;

use App\Models\CashMovement;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class ZReportDrawerTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    /** Fond 50 000, une vente espèces de 9 840 sur la session, un retrait de 1 000 : théorique 58 840. */
    private function scenario(): array
    {
        $r = $this->makeRestaurant(['name' => 'Chez Awa', 'ifu' => '1234567890123']);
        $cashier = $this->makeUser($r, 'cashier', 'Marie Caissière');
        $waiter = $this->makeUser($r, 'waiter', 'Jean Serveur');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse Principale'), $cashier, 50000);
        $order = $this->makePaidCashOrder($r, $waiter, $cashier, $session);
        CashMovement::create([
            'cash_session_id' => $session->id,
            'type' => 'out',
            'amount' => 1000,
            'reason' => 'Achat',
            'created_by' => $cashier->id,
        ]);

        return [$r, $cashier, $session, $order];
    }

    public function test_live_report_exposes_the_drawer_computed_from_the_sessions_of_the_day(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);

        $this->getJson('/api/stats/z-report')
            ->assertOk()
            ->assertJsonPath('cash_drawer.sessions_count', 1)
            ->assertJsonPath('cash_drawer.open_sessions_count', 1)
            ->assertJsonPath('cash_drawer.opening_balance', 50000)
            ->assertJsonPath('cash_drawer.cash_sales', 9840)
            ->assertJsonPath('cash_drawer.movements_in', 0)
            ->assertJsonPath('cash_drawer.movements_out', 1000)
            ->assertJsonPath('cash_drawer.expected_balance', 58840)
            ->assertJsonPath('cash_drawer.counted_balance', null)
            ->assertJsonPath('cash_drawer.difference', null);
    }

    public function test_drawer_shows_the_counted_amount_and_the_difference_once_the_session_is_closed(): void
    {
        [, $cashier, $session] = $this->scenario();
        Sanctum::actingAs($cashier);

        $this->postJson("/api/cash/sessions/{$session->id}/close", ['closing_balance' => 58000])->assertOk();

        $this->getJson('/api/stats/z-report')
            ->assertOk()
            ->assertJsonPath('cash_drawer.open_sessions_count', 0)
            ->assertJsonPath('cash_drawer.counted_balance', 58000)
            ->assertJsonPath('cash_drawer.difference', -840);
    }

    public function test_report_lists_the_closed_tickets(): void
    {
        [, $cashier, , $order] = $this->scenario();
        Sanctum::actingAs($cashier);

        $this->getJson('/api/stats/z-report')
            ->assertOk()
            ->assertJsonCount(1, 'tickets')
            ->assertJsonPath('tickets.0.order_id', $order->id)
            ->assertJsonPath('tickets.0.order_number', $order->order_number)
            ->assertJsonPath('tickets.0.table_number', $order->table->number)
            ->assertJsonPath('tickets.0.waiter_name', 'Jean Serveur')
            ->assertJsonPath('tickets.0.total', 9840)
            ->assertJsonPath('tickets.0.payments.0.method', 'cash')
            ->assertJsonPath('tickets.0.payments.0.amount', 9840);
    }

    public function test_live_report_announces_the_next_sequence(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);

        $expectedCode = 'Z-'.Carbon::now('Africa/Porto-Novo')->format('Ymd').'-0001';

        $this->getJson('/api/stats/z-report')
            ->assertOk()
            ->assertJsonPath('closed', false)
            ->assertJsonPath('next_sequence_number', 1)
            ->assertJsonPath('next_sequence_code', $expectedCode);
    }

    public function test_closing_uses_the_drawer_expected_balance_when_sessions_exist(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);

        $this->postJson('/api/stats/z-report/close', ['cash_counted' => 58840])
            ->assertCreated()
            ->assertJsonPath('cash_difference', 0)
            ->assertJsonPath('snapshot.cash_drawer.expected_balance', 58840)
            ->assertJsonPath('snapshot.tickets.0.total', 9840);
    }

    public function test_history_rows_carry_the_totals_of_each_closing(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);

        $this->postJson('/api/stats/z-report/close')->assertCreated();

        $this->getJson('/api/stats/z-report/closed')
            ->assertOk()
            ->assertJsonPath('data.0.total_revenue', 9840)
            ->assertJsonPath('data.0.total_subtotal', 8000)
            ->assertJsonPath('data.0.total_tax', 1440)
            ->assertJsonPath('data.0.total_service_charge', 400)
            ->assertJsonPath('data.0.paid_orders', 1)
            ->assertJsonPath('data.0.ifu', '1234567890123')
            ->assertJsonMissingPath('data.0.snapshot');
    }
}
