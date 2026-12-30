<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MenuListSpaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_menu_list_tells_the_space_of_each_category(): void
    {
        $restaurant = Restaurant::factory()->create();
        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $restaurant->id,
            'role' => 'manager',
        ]));

        $spaceId = $this->postJson('/api/menu-spaces', ['name' => 'Bar', 'type' => 'bar'])
            ->assertCreated()
            ->json('id');

        $this->getJson('/api/menu')
            ->assertOk()
            ->assertJsonPath('0.menu_space_id', $spaceId);
    }
}
