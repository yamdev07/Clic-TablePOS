<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableSpaceTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
    }

    private function actingAsRole(string $role): void
    {
        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => $role,
        ]));
    }

    private function makeTable(string $number, ?Restaurant $restaurant = null, ?string $space = null): Table
    {
        return Table::create(array_filter([
            'id' => (string) Str::uuid(),
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'number' => $number,
            'capacity' => 4,
            'status' => 'free',
            'space' => $space,
            'qr_code' => 'https://example.com/'.Str::random(8),
        ], fn ($v) => $v !== null));
    }

    public function test_a_space_is_created_with_numbered_tables(): void
    {
        $this->actingAsRole('admin');
        $this->makeTable('1');
        $this->makeTable('2');

        $response = $this->postJson('/api/tables/spaces', ['name' => 'Terrasse', 'table_count' => 3])
            ->assertCreated();

        $this->assertCount(3, $response->json('tables'));
             $this->assertSame(['1', '2', '3'], collect($response->json('tables'))->pluck('number')->all());

        foreach ($response->json('tables') as $table) {
            $this->assertSame('Terrasse', $table['space']);
            $this->assertSame('free', $table['status']);
            $this->assertSame(4, $table['capacity']);
            $this->assertGreaterThanOrEqual(0, $table['x_position']);
            $this->assertLessThanOrEqual(2000, $table['x_position']);
            $this->assertLessThanOrEqual(2000, $table['y_position']);
        }

        $this->assertSame(5, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_existing_tables_belong_to_the_default_space(): void
    {
        $this->actingAsRole('admin');
        $table = $this->makeTable('1');

        $this->assertSame('Salle principale', $table->fresh()->space);

        $this->getJson('/api/tables')->assertOk()->assertJsonFragment(['space' => 'Salle principale']);
    }

    public function test_only_admin_and_manager_can_create_a_space(): void
    {
        foreach (['admin', 'manager'] as $role) {
            $this->actingAsRole($role);
            $this->postJson('/api/tables/spaces', ['name' => "Espace {$role}", 'table_count' => 1])->assertCreated();
        }

        foreach (['waiter', 'cashier', 'kitchen'] as $role) {
            $this->actingAsRole($role);
            $this->postJson('/api/tables/spaces', ['name' => "Refusé {$role}", 'table_count' => 1])->assertForbidden();
            $this->assertDatabaseMissing('tables', ['space' => "Refusé {$role}"]);
        }
    }

    public function test_a_space_name_already_used_is_refused(): void
    {
        $this->actingAsRole('admin');
        $this->postJson('/api/tables/spaces', ['name' => 'Jardin', 'table_count' => 2])->assertCreated();

        $this->postJson('/api/tables/spaces', ['name' => 'Jardin', 'table_count' => 2])->assertStatus(422);

        $this->assertSame(2, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_another_restaurant_can_use_the_same_space_name(): void
    {
        $other = Restaurant::factory()->create();
        $this->makeTable('1', $other, 'Jardin');

        $this->actingAsRole('admin');
        $this->postJson('/api/tables/spaces', ['name' => 'Jardin', 'table_count' => 1])->assertCreated();
    }

    public function test_the_fifty_tables_limit_is_kept_and_nothing_is_created(): void
    {
        $this->actingAsRole('admin');
        for ($i = 1; $i <= 45; $i++) {
            $this->makeTable((string) $i);
        }

        $this->postJson('/api/tables/spaces', ['name' => 'Rooftop', 'table_count' => 6])->assertStatus(422);

        $this->assertSame(45, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_invalid_payloads_are_refused(): void
    {
        $this->actingAsRole('admin');

        foreach ([
            ['table_count' => 3],
            ['name' => 'Terrasse'],
            ['name' => 'Terrasse', 'table_count' => 0],
            ['name' => 'Terrasse', 'table_count' => 31],
            ['name' => 'Terrasse', 'table_count' => 'abc'],
        ] as $payload) {
            $this->postJson('/api/tables/spaces', $payload)->assertStatus(422);
        }

        $this->assertDatabaseMissing('tables', ['space' => 'Terrasse']);
    }
}
