<?php

namespace Tests\Feature;

use App\Models\CashMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashSessionPdfTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function sessionWithActivity(): array
    {
        $r = $this->makeRestaurant(['name' => 'Chez Awa', 'ifu' => '1234567890123']);
        $cashier = $this->makeUser($r, 'cashier', 'Marie Caissière');
        $waiter = $this->makeUser($r, 'waiter');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse Principale', 'Accueil'), $cashier, 50000);
        $this->makePaidCashOrder($r, $waiter, $cashier, $session);
        CashMovement::create([
            'cash_session_id' => $session->id,
            'type' => 'out',
            'amount' => 1000,
            'reason' => 'Dépôt en banque',
            'created_by' => $cashier->id,
        ]);

        return [$r, $cashier, $session];
    }

    public function test_an_open_session_report_can_be_downloaded_as_pdf(): void
    {
        [, $cashier, $session] = $this->sessionWithActivity();
        Sanctum::actingAs($cashier);

        $response = $this->get("/api/cash/sessions/{$session->id}/report.pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString($session->code, $response->headers->get('Content-Disposition'));
    }

    public function test_a_closed_session_report_can_be_downloaded_as_pdf(): void
    {
        [, $cashier, $session] = $this->sessionWithActivity();
        Sanctum::actingAs($cashier);
        $this->postJson("/api/cash/sessions/{$session->id}/close", ['closing_balance' => 58000])->assertOk();

        $response = $this->get("/api/cash/sessions/{$session->id}/report.pdf");

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_the_pdf_is_reserved_to_cash_roles_and_to_the_own_restaurant(): void
    {
        [$r, , $session] = $this->sessionWithActivity();

        Sanctum::actingAs($this->makeUser($r, 'waiter'));
        $this->get("/api/cash/sessions/{$session->id}/report.pdf")->assertForbidden();

        Sanctum::actingAs($this->makeUser($this->makeRestaurant(), 'cashier'));
        $this->get("/api/cash/sessions/{$session->id}/report.pdf")->assertNotFound();
    }
}
