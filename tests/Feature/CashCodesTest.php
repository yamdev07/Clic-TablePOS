<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashCodesTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_registers_get_sequential_codes_per_restaurant(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();

        $a1 = $this->makeRegister($a, 'Principale');
        $a2 = $this->makeRegister($a, 'Terrasse');
        $b1 = $this->makeRegister($b, 'Bar');

        $this->assertSame('CAISSE-01', $a1->fresh()->code);
        $this->assertSame('CAISSE-02', $a2->fresh()->code);
        $this->assertSame('CAISSE-01', $b1->fresh()->code);
    }

    public function test_register_created_by_api_gets_a_code_and_a_location(): void
    {
        $r = $this->makeRestaurant();
        Sanctum::actingAs($this->makeUser($r, 'manager'));

        $this->postJson('/api/cash/registers', ['name' => 'Caisse Terrasse', 'location' => 'Terrasse'])
            ->assertCreated()
            ->assertJsonPath('code', 'CAISSE-01')
            ->assertJsonPath('location', 'Terrasse');
    }

    public function test_session_codes_follow_the_day_sequence_per_restaurant(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 09:00:00', 'UTC'));

        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();
        $ua = $this->makeUser($a, 'cashier');
        $ub = $this->makeUser($b, 'cashier');
        $a1 = $this->makeRegister($a, 'A1');
        $a2 = $this->makeRegister($a, 'A2');
        $b1 = $this->makeRegister($b, 'B1');

        $this->assertSame('SC-20261126-001', $this->openSessionFor($a1, $ua)->code);
        $this->assertSame('SC-20261126-002', $this->openSessionFor($a2, $ua)->code);
        $this->assertSame('SC-20261126-001', $this->openSessionFor($b1, $ub)->code);

        Carbon::setTestNow(Carbon::parse('2026-11-27 09:00:00', 'UTC'));
        $this->assertSame('SC-20261127-001', $this->openSessionFor($a1, $ua)->code);
    }

    public function test_session_day_uses_the_restaurant_timezone(): void
    {
        // 23h30 UTC = 00h30 le lendemain à Porto-Novo (UTC+1)
        Carbon::setTestNow(Carbon::parse('2026-11-26 23:30:00', 'UTC'));

        $r = $this->makeRestaurant();
        $session = $this->openSessionFor($this->makeRegister($r), $this->makeUser($r, 'cashier'));

        $this->assertSame('SC-20261127-001', $session->code);
    }
}
