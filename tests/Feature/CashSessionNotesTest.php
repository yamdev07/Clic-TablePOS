<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashSessionNotesTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_open_accepts_a_note_and_returns_the_code(): void
    {
        $r = $this->makeRestaurant();
        $register = $this->makeRegister($r, 'Caisse Principale', 'Accueil');
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $response = $this->postJson('/api/cash/sessions/open', [
            'cash_register_id' => $register->id,
            'opening_balance' => 50000,
            'opening_note' => 'Fond vérifié avec le gérant',
        ])->assertCreated()
            ->assertJsonPath('opening_note', 'Fond vérifié avec le gérant')
            ->assertJsonPath('cash_register.code', 'CAISSE-01')
            ->assertJsonPath('cash_register.location', 'Accueil');

        $this->assertMatchesRegularExpression('/^SC-\d{8}-001$/', $response->json('code'));
    }

    public function test_notes_are_optional_and_limited_to_500_characters(): void
    {
        $r = $this->makeRestaurant();
        $register = $this->makeRegister($r);
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $this->postJson('/api/cash/sessions/open', [
            'cash_register_id' => $register->id,
            'opening_balance' => 1000,
            'opening_note' => str_repeat('a', 501),
        ])->assertStatus(422)->assertJsonValidationErrors('opening_note');

        $this->postJson('/api/cash/sessions/open', [
            'cash_register_id' => $register->id,
            'opening_balance' => 1000,
        ])->assertCreated()->assertJsonPath('opening_note', null);
    }

    public function test_close_accepts_a_note_and_the_report_exposes_code_notes_and_register(): void
    {
        $r = $this->makeRestaurant();
        $register = $this->makeRegister($r, 'Caisse Principale', 'Accueil');
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $session = $this->postJson('/api/cash/sessions/open', [
            'cash_register_id' => $register->id,
            'opening_balance' => 50000,
            'opening_note' => 'Ouverture',
        ])->assertCreated()->json();

        $this->postJson("/api/cash/sessions/{$session['id']}/close", [
            'closing_balance' => 49000,
            'closing_note' => 'Écart de 1 000 : monnaie rendue en trop',
        ])->assertOk()->assertJsonPath('closing_note', 'Écart de 1 000 : monnaie rendue en trop');

        $this->getJson("/api/cash/sessions/{$session['id']}/report")
            ->assertOk()
            ->assertJsonPath('code', $session['code'])
            ->assertJsonPath('opening_note', 'Ouverture')
            ->assertJsonPath('closing_note', 'Écart de 1 000 : monnaie rendue en trop')
            ->assertJsonPath('cash_register.code', 'CAISSE-01')
            ->assertJsonPath('cash_register.location', 'Accueil')
            ->assertJsonPath('difference', -1000);
    }
}
