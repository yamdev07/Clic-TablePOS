<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformTeamTest extends TestCase
{
    use RefreshDatabase;

    public function test_sub_admin_rights_appointment_and_revocation(): void
    {
        $super = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        $waiter = User::factory()->create();
        $other = User::factory()->create();
        $soleAdmin = User::factory()->create(['role' => 'admin']);
        $restaurantId = $waiter->restaurant_id;

        Sanctum::actingAs($super);
        $this->postJson("/api/platform/team/{$soleAdmin->id}")->assertUnprocessable();
        $this->postJson("/api/platform/team/{$waiter->id}")->assertOk();

        Sanctum::actingAs($waiter->fresh());
        $this->getJson('/api/platform/restaurants')->assertOk();
        $this->patchJson("/api/platform/users/{$other->id}/block")->assertOk();
        $this->patchJson("/api/platform/users/{$super->id}", ['name' => 'X', 'email' => 'x@x.com'])->assertUnprocessable();
        $this->patchJson("/api/platform/users/{$other->id}", ['name' => 'X', 'email' => 'x@x.com', 'password' => 'secret12'])->assertForbidden();
        $this->getJson('/api/platform/logs')->assertForbidden();
        $this->postJson("/api/platform/team/{$other->id}")->assertForbidden();
        $this->getJson('/api/tables')->assertForbidden();

        Sanctum::actingAs($super);
        $this->deleteJson("/api/platform/team/{$waiter->id}")->assertOk();
        $this->assertDatabaseHas('users', ['id' => $waiter->id, 'role' => 'waiter', 'restaurant_id' => $restaurantId]);
    }
}
