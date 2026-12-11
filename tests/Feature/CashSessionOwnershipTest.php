<?php

namespace Tests\Feature;

use App\Models\CashSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashSessionOwnershipTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function close(CashSession $session)
    {
        return $this->postJson("/api/cash/sessions/{$session->id}/close", ['closing_balance' => 10000]);
    }

    public function test_a_cashier_closes_her_own_session(): void
    {
        $r = $this->makeRestaurant();
        $awa = $this->makeUser($r, 'cashier', 'Awa');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse 1'), $awa);

        Sanctum::actingAs($awa);
        $this->close($session)->assertOk();

        $this->assertSame('closed', $session->fresh()->status);
        $this->assertSame($awa->id, $session->fresh()->closed_by);
    }

    public function test_a_cashier_cannot_close_a_colleagues_session(): void
    {
        $r = $this->makeRestaurant();
        $awa = $this->makeUser($r, 'cashier', 'Awa');
        $fatou = $this->makeUser($r, 'cashier', 'Fatou');
        $session = $this->openSessionFor($this->makeRegister($r, 'Caisse 1'), $awa);

        Sanctum::actingAs($fatou);
        $this->close($session)->assertForbidden();

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_manager_and_admin_can_close_any_session(): void
    {
        $r = $this->makeRestaurant();
        $awa = $this->makeUser($r, 'cashier', 'Awa');

        foreach (['manager', 'admin'] as $i => $role) {
            $session = $this->openSessionFor($this->makeRegister($r, "Caisse {$i}"), $awa);

            Sanctum::actingAs($this->makeUser($r, $role));
            $this->close($session)->assertOk();

            $this->assertSame('closed', $session->fresh()->status);
        }
    }
}
