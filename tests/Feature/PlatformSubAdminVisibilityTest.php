<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformSubAdminVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function platformUser(string $role): User
    {
        return User::factory()->create(['role' => $role, 'restaurant_id' => null]);
    }

    private function visibleIds(User $viewer): array
    {
        Sanctum::actingAs($viewer);

        return collect($this->getJson('/api/platform/users')->assertOk()->json('users.data'))
            ->pluck('id')->all();
    }

    public function test_a_sub_admin_does_not_see_the_other_sub_admins(): void
    {
        $me = $this->platformUser('sous_admin');
        $other = $this->platformUser('sous_admin');

        $ids = $this->visibleIds($me);

        $this->assertContains($me->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_the_super_admin_sees_every_sub_admin(): void
    {
        $first = $this->platformUser('sous_admin');
        $second = $this->platformUser('sous_admin');

        $ids = $this->visibleIds($this->platformUser('super_admin'));

        $this->assertContains($first->id, $ids);
        $this->assertContains($second->id, $ids);
    }
}
