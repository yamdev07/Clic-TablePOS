<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class ZReportRestaurantTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_live_z_report_exposes_the_restaurant_identity(): void
    {
        $r = $this->makeRestaurant([
            'name' => 'Chez Awa',
            'ifu' => '1234567890123',
            'rccm' => 'RB/COT/26 A 1234',
            'phone' => '+22997000000',
            'address' => 'Akpakpa, Cotonou',
        ]);
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $this->getJson('/api/stats/z-report')
            ->assertOk()
            ->assertJsonPath('restaurant.name', 'Chez Awa')
            ->assertJsonPath('restaurant.ifu', '1234567890123')
            ->assertJsonPath('restaurant.rccm', 'RB/COT/26 A 1234')
            ->assertJsonPath('restaurant.phone', '+22997000000')
            ->assertJsonPath('restaurant.address', 'Akpakpa, Cotonou');
    }

    public function test_closed_z_report_keeps_the_identity_it_had_at_closing(): void
    {
        $r = $this->makeRestaurant(['name' => 'Chez Awa', 'ifu' => '1234567890123']);
        Sanctum::actingAs($this->makeUser($r, 'cashier'));

        $id = $this->postJson('/api/stats/z-report/close')
            ->assertCreated()
            ->assertJsonPath('snapshot.restaurant.ifu', '1234567890123')
            ->json('id');

        $r->update(['name' => 'Nouveau nom']);

        $this->getJson("/api/stats/z-report/closed/{$id}")
            ->assertOk()
            ->assertJsonPath('snapshot.restaurant.name', 'Chez Awa');
    }
}
