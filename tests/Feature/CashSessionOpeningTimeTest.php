<?php

namespace Tests\Feature;

use App\Models\CashSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashSessionOpeningTimeTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function oldSession($register, $user, $openedAt): CashSession
    {
        return CashSession::create([
            'cash_register_id' => $register->id,
            'status' => 'open',
            'opening_balance' => 10000,
            'opened_by' => $user->id,
            'opened_at' => $openedAt,
        ]);
    }

    public function test_closing_a_session_keeps_its_opening_time(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $openedAt = now()->subHours(5)->startOfSecond();
        $session = $this->oldSession($this->makeRegister($r), $cashier, $openedAt);

        Sanctum::actingAs($cashier);
        $this->postJson("/api/cash/sessions/{$session->id}/close", ['closing_balance' => 10000])->assertOk();

        $this->assertSame($openedAt->toDateTimeString(), $session->fresh()->opened_at->toDateTimeString());
    }

    public function test_any_update_of_a_session_keeps_its_opening_time(): void
    {
        $r = $this->makeRestaurant();
        $openedAt = now()->subHours(3)->startOfSecond();
        $session = $this->oldSession($this->makeRegister($r), $this->makeUser($r, 'cashier'), $openedAt);

        $session->update(['expected_balance' => 5000]);

        $this->assertSame($openedAt->toDateTimeString(), $session->fresh()->opened_at->toDateTimeString());
    }
}
