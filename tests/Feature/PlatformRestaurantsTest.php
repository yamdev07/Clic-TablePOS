<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformRestaurantsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_creates_suspends_and_annotates_a_restaurant(): void
    {
        $super = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        Sanctum::actingAs($super);
        $id = $this->postJson('/api/platform/restaurants', [
            'restaurant_name' => 'Chez Test', 'name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'Secret1234',
        ])->assertCreated()->json('id');
        $url = "/api/platform/restaurants/{$id}";

        $this->patchJson($url, ['status' => 'suspended', 'reason' => 'Impayé'])->assertOk();
        $this->patchJson($url, ['platform_note' => 'NoteSecrete'])->assertOk();
        $this->getJson('/api/platform/restaurants?search=chez test')->assertOk()
            ->assertJsonPath('data.0.users.0.name', 'Ana')
            ->assertJsonPath('data.0.suspended_reason', 'Impayé')
            ->assertJsonPath('data.0.platform_note', 'NoteSecrete');

        $this->patchJson($url, ['status' => 'active'])->assertOk();
        $this->assertDatabaseHas('restaurants', ['id' => $id, 'suspended_reason' => null]);

        Sanctum::actingAs(User::where('email', 'ana@example.com')->firstOrFail());
        $this->getJson('/api/restaurant')->assertOk()->assertDontSee('NoteSecrete');
        $this->postJson('/api/platform/restaurants', [])->assertForbidden();
    }
}
