<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_deletion_archives_and_is_reserved_to_super_admin(): void
    {
        $super = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        $sub = User::factory()->create(['restaurant_id' => null, 'role' => 'sous_admin']);
        $admin = User::factory()->create(['role' => 'admin']);
        $waiter = User::factory()->create(['restaurant_id' => $admin->restaurant_id]);

        Sanctum::actingAs($sub);
        $this->deleteJson("/api/platform/users/{$waiter->id}")->assertForbidden();

        Sanctum::actingAs($super);
        $this->deleteJson("/api/platform/users/{$super->id}")->assertUnprocessable();
        $this->deleteJson("/api/platform/users/{$admin->id}")->assertUnprocessable();
        $this->deleteJson("/api/platform/users/{$waiter->id}")->assertOk();
        $this->getJson('/api/platform/users')->assertJsonPath('counts.total', 3);
        $this->deleteJson("/api/platform/restaurants/{$admin->restaurant_id}")->assertOk();
        $this->getJson('/api/platform/restaurants')->assertJsonPath('total', 0);
        $this->getJson('/api/platform/stats')->assertJsonPath('restaurants', 0);

        $this->assertDatabaseHas('users', ['id' => $waiter->id]);
        foreach ([$admin, $waiter] as $user) {
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
        }
    }
}
