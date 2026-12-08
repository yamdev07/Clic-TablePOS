<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableNumberUniquenessTest extends TestCase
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

    private function makeTable(string $number, ?Restaurant $restaurant = null): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'number' => $number,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    public function test_a_duplicate_number_is_refused_with_422(): void
    {
        $this->makeTable('5');

        $this->postJson('/api/tables', ['number' => '5', 'capacity' => 4])->assertStatus(422);

        $this->assertSame(1, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_another_restaurant_can_use_the_same_number(): void
    {
        $other = Restaurant::factory()->create();
        $this->makeTable('5', $other);

        $this->postJson('/api/tables', ['number' => '5', 'capacity' => 4])->assertCreated();
    }

    public function test_renaming_to_a_taken_number_is_refused(): void
    {
        $this->makeTable('1');
        $second = $this->makeTable('2');

        $this->putJson("/api/tables/{$second->id}", ['number' => '1'])->assertStatus(422);

        $this->assertSame('2', $second->fresh()->number);
    }

    public function test_keeping_its_own_number_is_allowed(): void
    {
        $table = $this->makeTable('3');

        $this->putJson("/api/tables/{$table->id}", ['number' => '3', 'capacity' => 6])->assertOk();

        $this->assertSame(6, $table->fresh()->capacity);
    }
}
