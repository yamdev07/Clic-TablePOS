<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableCreationTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => 'admin',
        ]));
    }

    public function test_a_table_is_created_at_the_given_position(): void
    {
        $response = $this->postJson('/api/tables', [
            'number' => '1',
            'capacity' => 4,
            'x_position' => 185,
            'y_position' => 330,
        ])->assertCreated();

        $this->assertDatabaseHas('tables', [
            'id' => $response->json('id'),
            'x_position' => 185,
            'y_position' => 330,
        ]);
    }

    public function test_a_table_without_position_starts_at_the_origin(): void
    {
        $response = $this->postJson('/api/tables', [
            'number' => '1',
            'capacity' => 4,
        ])->assertCreated();

        $this->assertDatabaseHas('tables', [
            'id' => $response->json('id'),
            'x_position' => 0,
            'y_position' => 0,
        ]);
    }

    public function test_invalid_positions_are_refused(): void
    {
        foreach ([
            ['x_position' => 2001, 'y_position' => 0],
            ['x_position' => 0, 'y_position' => -1],
            ['x_position' => 'abc', 'y_position' => 0],
        ] as $position) {
            $this->postJson('/api/tables', array_merge(['number' => '1', 'capacity' => 4], $position))
                ->assertStatus(422);
        }

        $this->assertDatabaseMissing('tables', ['restaurant_id' => $this->restaurant->id]);
    }
}
