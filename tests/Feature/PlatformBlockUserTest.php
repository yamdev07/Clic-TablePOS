<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformBlockUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_block_cannot_be_undone_by_restaurant_admin(): void
    {
        $waiter = User::factory()->create();
        $admin = User::factory()->create(['restaurant_id' => $waiter->restaurant_id, 'role' => 'admin']);
        $super = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        $login = ['email' => $waiter->email, 'password' => 'password'];

        Sanctum::actingAs($super);
        $this->patchJson("/api/platform/users/{$waiter->id}/block", ['reason' => 'Test'])->assertOk();
        $this->patchJson("/api/platform/users/{$super->id}/block")->assertUnprocessable();

        Sanctum::actingAs($admin);
        $this->putJson("/api/users/{$waiter->id}", ['is_active' => true])->assertOk();
        $this->patchJson("/api/platform/users/{$waiter->id}/unblock")->assertForbidden();
        $this->postJson('/api/login', $login)->assertForbidden();

        Sanctum::actingAs($super);
        $this->patchJson("/api/platform/users/{$waiter->id}/unblock")->assertOk();
        $this->postJson('/api/login', $login)->assertOk();
        $this->assertDatabaseCount('platform_logs', 2);
    }
}
