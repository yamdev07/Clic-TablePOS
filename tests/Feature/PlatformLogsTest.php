<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_restaurant_actions_are_logged_once(): void
    {
        $restaurant = Restaurant::factory()->create(['status' => 'trial', 'trial_ends_at' => now()->addDay()]);
        Sanctum::actingAs(User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']));
        $url = "/api/platform/restaurants/{$restaurant->id}";

        $this->patchJson($url, ['status' => 'suspended'])->assertOk();
        $this->patchJson($url, ['status' => 'suspended'])->assertOk();
        $this->patchJson($url, ['trial_ends_at' => now()->addDays(15)->toISOString()])->assertOk();

        $this->getJson('/api/platform/logs')->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.action', 'restaurant.trial_extended')
            ->assertJsonPath('data.1.action', 'restaurant.suspended');
        $this->getJson('/api/platform/logs?type=user')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_restaurant_admin_cannot_read_platform_logs(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->getJson('/api/platform/logs')->assertForbidden();
    }
}
