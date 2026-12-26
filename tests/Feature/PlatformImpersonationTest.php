<?php

namespace Tests\Feature;

use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_temporary_access_is_limited_and_logged(): void
    {
        $super = User::factory()->create(['restaurant_id' => null, 'role' => 'super_admin']);
        $owner = User::factory()->create(['role' => 'admin']);
        $table = Table::factory()->create(['restaurant_id' => $owner->restaurant_id]);
        $foreign = Table::factory()->create();
        $login = $super->createToken('test')->plainTextToken;
        $start = "/api/platform/restaurants/{$owner->restaurant_id}/impersonate";

        $token = $this->as($login)->postJson($start)->assertOk()->json('token');

        $this->as($token)->getJson('/api/me')->assertOk()->assertJsonPath('role', 'admin')->assertJsonPath('impersonating', true);
        $this->as($token)->getJson("/api/tables/{$table->id}")->assertOk();
        $this->as($token)->getJson("/api/tables/{$foreign->id}")->assertNotFound();
        $this->as($token)->postJson('/api/stock/alerts/read-all')->assertOk();
        $this->as($token)->postJson('/api/users', [])->assertForbidden();
        $this->as($token)->getJson('/api/platform/restaurants')->assertForbidden();
        $this->as($token)->postJson('/api/logout')->assertOk();
        $this->as($token)->getJson('/api/me')->assertUnauthorized();

        $this->assertDatabaseHas('users', ['id' => $super->id, 'role' => 'super_admin', 'restaurant_id' => null]);
        foreach (['started', 'action', 'ended'] as $step) {
            $this->assertDatabaseHas('platform_logs', ['action' => "impersonation.{$step}", 'actor_role' => 'super_admin']);
        }

        $second = $this->as($login)->postJson($start)->json('token');
        $this->travel(2)->hours();
        $this->as($second)->getJson('/api/me')->assertUnauthorized();
    }
}
