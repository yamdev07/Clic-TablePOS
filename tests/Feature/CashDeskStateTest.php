<?php

namespace Tests\Feature;

use App\Models\CashSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashDeskStateTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_summary_tells_whether_an_open_session_is_required(): void
    {
        $r = $this->makeRestaurant();
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        config(['cash.require_open_session' => true]);
        $this->getJson('/api/cash/summary')->assertOk()->assertJsonPath('require_open_session', true);

        config(['cash.require_open_session' => false]);
        $this->getJson('/api/cash/summary')->assertOk()->assertJsonPath('require_open_session', false);
    }

    public function test_registers_count_their_closed_sessions(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $register = $this->makeRegister($r, 'Caisse Principale');

        foreach ([1, 2] as $day) {
            CashSession::create([
                'cash_register_id' => $register->id,
                'status' => 'closed',
                'opening_balance' => 1000,
                'opened_by' => $cashier->id,
                'opened_at' => now()->subDays($day),
                'closed_by' => $cashier->id,
                'closed_at' => now()->subDays($day)->addHours(8),
            ]);
        }
        $this->openSessionFor($register, $cashier);

        Sanctum::actingAs($cashier);
        $this->getJson('/api/cash/registers')
            ->assertOk()
            ->assertJsonPath('data.0.closed_sessions_count', 2);
    }
}
