<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class ZReportPdfTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function scenario(): array
    {
        $r = $this->makeRestaurant(['name' => 'Chez Awa', 'ifu' => '1234567890123']);
        $cashier = $this->makeUser($r, 'cashier', 'Marie Caissière');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse Principale'), $cashier, 50000);
        $this->makePaidCashOrder($r, $this->makeUser($r, 'waiter'), $cashier, $session);

        return [$r, $cashier];
    }

    public function test_the_live_report_downloads_as_a4_and_as_ticket(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);

        foreach (['a4', 'ticket'] as $format) {
            $response = $this->get("/api/stats/z-report/pdf?format={$format}");

            $response->assertOk();
            $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'), $format);
            $this->assertStringStartsWith('%PDF', $response->getContent(), $format);
        }
    }

    public function test_archived_report_pdf_downloads_with_its_sequence_code_in_the_file_name(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);
        $closed = $this->postJson('/api/stats/z-report/close')->assertCreated();
        $id = $closed->json('id');
        $code = $closed->json('code');

        $response = $this->get("/api/stats/z-report/pdf?report_id={$id}");

        $response->assertOk();
        $this->assertStringContainsString($code, $response->headers->get('Content-Disposition'));
    }

    public function test_the_closed_report_names_the_person_who_closed_it_in_history_and_detail(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);
        $id = $this->postJson('/api/stats/z-report/close')->assertCreated()->json('id');

        $this->getJson("/api/stats/z-report/closed/{$id}")
            ->assertOk()
            ->assertJsonPath('closed_by.name', 'Marie Caissière');
    }

    public function test_the_pdf_validates_its_parameters(): void
    {
        [, $cashier] = $this->scenario();
        Sanctum::actingAs($cashier);

        $this->getJson('/api/stats/z-report/pdf?format=carre')->assertStatus(422);
        $this->getJson('/api/stats/z-report/pdf?date=pas-une-date')->assertStatus(422);
    }

    public function test_the_pdf_is_reserved_to_the_cash_roles(): void
    {
        [$r] = $this->scenario();
        Sanctum::actingAs($this->makeUser($r, 'waiter'));

        $this->get('/api/stats/z-report/pdf')->assertForbidden();
    }
}
