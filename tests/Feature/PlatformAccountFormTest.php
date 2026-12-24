<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformAccountFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_creates_and_updates_an_account(): void
    {
        $restaurant = Restaurant::factory()->create();
        $super = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        Sanctum::actingAs($super);
        $data = ['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret12', 'role' => 'manager', 'restaurant_id' => $restaurant->id];

        $this->postJson('/api/platform/users', [...$data, 'role' => 'super_admin'])->assertUnprocessable();
        $id = $this->postJson('/api/platform/users', $data)->assertCreated()->json('id');
        $this->patchJson("/api/platform/users/{$id}", ['name' => 'Ana B', 'email' => 'ana@example.com', 'password' => 'nouveau12', 'platform_note' => 'Suivi'])->assertOk();
        $this->patchJson("/api/platform/users/{$super->id}", ['name' => 'X', 'email' => 'x@example.com'])->assertUnprocessable();
        $this->getJson('/api/platform/users?search=ana@')->assertJsonPath('users.data.0.platform_note', 'Suivi');
        $this->assertDatabaseCount('platform_logs', 2);

        $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'nouveau12'])->assertOk();
        Sanctum::actingAs(User::findOrFail($id));
        $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('platform_note');
        $this->postJson('/api/platform/users', $data)->assertForbidden();
    }
}
