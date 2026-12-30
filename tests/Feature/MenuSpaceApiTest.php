<?php

namespace Tests\Feature;

use App\Models\MenuSpace;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MenuSpaceApiTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $role, ?Restaurant $restaurant = null): Restaurant
    {
        $restaurant ??= Restaurant::factory()->create();

        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $restaurant->id,
            'role' => $role,
        ]));

        return $restaurant;
    }

    public function test_each_type_of_space_gets_its_categories(): void
    {
        $this->actingAsRole('manager');

        $this->postJson('/api/menu-spaces', ['name' => 'Restaurant', 'type' => 'restaurant'])
            ->assertCreated()
            ->assertJsonCount(4, 'categories');

        $this->postJson('/api/menu-spaces', ['name' => 'Bar', 'type' => 'bar'])
            ->assertCreated()
            ->assertJsonCount(18, 'categories');

        $this->postJson('/api/menu-spaces', ['name' => 'Terrasse', 'type' => 'other'])
            ->assertCreated()
            ->assertJsonCount(22, 'categories');
    }

    public function test_a_waiter_cannot_create_a_space(): void
    {
        $this->actingAsRole('waiter');

        $this->postJson('/api/menu-spaces', ['name' => 'Bar', 'type' => 'bar'])->assertForbidden();

        $this->assertSame(0, MenuSpace::count());
    }

    public function test_the_same_name_cannot_be_used_twice(): void
    {
        $this->actingAsRole('admin');
        $this->postJson('/api/menu-spaces', ['name' => 'Bar', 'type' => 'bar'])->assertCreated();

        $this->postJson('/api/menu-spaces', ['name' => 'Bar', 'type' => 'bar'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_a_restaurant_only_sees_its_own_spaces(): void
    {
        $this->actingAsRole('admin');
        $this->postJson('/api/menu-spaces', ['name' => 'Bar', 'type' => 'bar'])->assertCreated();

        $this->actingAsRole('admin');

        $this->getJson('/api/menu-spaces')->assertOk()->assertJsonCount(0);
    }
}
