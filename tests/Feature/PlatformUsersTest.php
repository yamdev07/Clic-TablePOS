<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_sees_filters_and_searches_all_accounts(): void
    {
        $open = Restaurant::factory()->create(['status' => 'active']);
        $closed = Restaurant::factory()->create(['status' => 'suspended']);
        $admin = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        User::factory()->create(['restaurant_id' => $open->id, 'name' => 'Zzunique']);
        User::factory()->create(['restaurant_id' => $open->id, 'is_active' => false]);
        User::factory()->create(['restaurant_id' => $closed->id]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/platform/users')->assertOk()
            ->assertJsonPath('users.total', 4)
            ->assertJsonPath('users.data.0.id', $admin->id)
            ->assertJsonPath('counts.active', 2)
            ->assertJsonPath('counts.blocked', 2)
            ->assertJsonPath('counts.platform', 1)
            ->assertJsonMissingPath('users.data.0.password');

        $this->getJson('/api/platform/users?status=blocked')->assertOk()->assertJsonPath('users.total', 2);
        $this->getJson('/api/platform/users?search=zzuni')->assertOk()->assertJsonPath('users.total', 1);
    }

    public function test_restaurant_admin_cannot_list_platform_accounts(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->getJson('/api/platform/users')->assertForbidden();
    }
}
