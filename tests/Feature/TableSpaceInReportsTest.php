<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class TableSpaceInReportsTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function paidOrderOnTerrasse(): array
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier', 'Marie Caissière');
        $waiter = $this->makeUser($r, 'waiter');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse Principale'), $cashier, 50000);
        $order = $this->makePaidCashOrder($r, $waiter, $cashier, $session);
        $order->table->update(['space' => 'Terrasse']);

        Sanctum::actingAs($cashier);

        return [$order, $session];
    }

    public function test_the_cash_session_report_carries_the_table_space(): void
    {
        [$order, $session] = $this->paidOrderOnTerrasse();

        $this->getJson("/api/cash/sessions/{$session->id}/report")
            ->assertOk()
            ->assertJsonPath('cash_payments.0.table_number', $order->table->number)
            ->assertJsonPath('cash_payments.0.table_space', 'Terrasse');
    }

    public function test_the_z_report_tickets_carry_the_table_space(): void
    {
        [$order] = $this->paidOrderOnTerrasse();

        $data = $this->getJson('/api/stats/z-report')->assertOk()->json();
        $ticket = collect($data['tickets'] ?? [])->firstWhere('order_id', $order->id);

        $this->assertNotNull($ticket, 'Le ticket de la commande payée est absent du rapport Z.');
        $this->assertSame($order->table->number, $ticket['table_number']);
        $this->assertSame('Terrasse', $ticket['table_space']);
    }
}
