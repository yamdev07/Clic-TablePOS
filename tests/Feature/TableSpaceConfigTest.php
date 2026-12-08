<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableSpaceConfigTest extends TestCase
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

    private function makeTable(string $number, string $space, array $extra = [], ?Restaurant $restaurant = null): Table
    {
        return Table::create(array_merge([
            'id' => (string) Str::uuid(),
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'number' => $number,
            'space' => $space,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ], $extra));
    }

    private function configure(string $space, array $capacities)
    {
        return $this->putJson('/api/tables/spaces/config', [
            'space' => $space,
            'tables' => array_map(fn ($c) => ['capacity' => $c], $capacities),
        ]);
    }

    public function test_capacities_are_updated_and_new_tables_continue_the_numbering(): void
    {
        $this->actingAsRole('admin');
        $main1 = $this->makeTable('1', 'Salle principale');
        $main2 = $this->makeTable('2', 'Salle principale');
        $t3 = $this->makeTable('3', 'Terrasse');
        $t4 = $this->makeTable('4', 'Terrasse');

        $response = $this->configure('Terrasse', [2, 6, 8])->assertOk();

        $tables = collect($response->json('tables'));
        $this->assertSame(['3', '4', '5'], $tables->pluck('number')->all());
        $this->assertSame([2, 6, 8], $tables->pluck('capacity')->all());
        $this->assertSame(['Terrasse'], $tables->pluck('space')->unique()->values()->all());

        $this->assertSame(2, $t3->fresh()->capacity);
        $this->assertSame(6, $t4->fresh()->capacity);
        $this->assertSame(4, $main1->fresh()->capacity);
        $this->assertSame(4, $main2->fresh()->capacity);
        $this->assertSame(5, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_a_new_table_does_not_land_on_an_existing_one(): void
    {
        $this->actingAsRole('admin');
        $this->makeTable('1', 'Terrasse', ['x_position' => 40, 'y_position' => 40]);

        $response = $this->configure('Terrasse', [4, 4])->assertOk();

        $new = collect($response->json('tables'))->last();
        $this->assertTrue(abs($new['x_position'] - 40) >= 118 || abs($new['y_position'] - 40) >= 118);
    }

    public function test_reducing_removes_the_last_free_tables_of_the_space(): void
    {
        $this->actingAsRole('admin');
        $this->makeTable('1', 'Salle principale');
        $keep = $this->makeTable('3', 'Terrasse');
        $drop4 = $this->makeTable('4', 'Terrasse');
        $drop5 = $this->makeTable('5', 'Terrasse');

        $this->configure('Terrasse', [6])->assertOk();

        $this->assertSame(6, $keep->fresh()->capacity);
        $this->assertDatabaseMissing('tables', ['id' => $drop4->id]);
        $this->assertDatabaseMissing('tables', ['id' => $drop5->id]);
        $this->assertSame(2, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_a_reduction_is_refused_as_a_whole_when_a_removed_table_is_not_free(): void
    {
        $this->actingAsRole('admin');
        $keep = $this->makeTable('3', 'Terrasse');
        $busy = $this->makeTable('4', 'Terrasse', ['status' => 'reserved']);

        $this->configure('Terrasse', [8])->assertStatus(422);

        $this->assertSame(4, $keep->fresh()->capacity);
        $this->assertDatabaseHas('tables', ['id' => $busy->id]);
    }

    public function test_the_fifty_tables_limit_refuses_everything(): void
    {
        $this->actingAsRole('admin');
        for ($i = 1; $i <= 48; $i++) {
            $this->makeTable((string) $i, 'Salle principale');
        }
        $a = $this->makeTable('49', 'Terrasse');
        $this->makeTable('50', 'Terrasse');

        $this->configure('Terrasse', [6, 4, 4])->assertStatus(422);

        $this->assertSame(4, $a->fresh()->capacity);
        $this->assertSame(50, Table::where('restaurant_id', $this->restaurant->id)->count());
    }

    public function test_only_admin_and_manager_can_configure(): void
    {
        $table = $this->makeTable('1', 'Terrasse');

        foreach (['waiter', 'cashier', 'kitchen'] as $role) {
            $this->actingAsRole($role);
            $this->configure('Terrasse', [9])->assertForbidden();
            $this->assertSame(4, $table->fresh()->capacity);
        }

        foreach (['admin', 'manager'] as $role) {
            $this->actingAsRole($role);
            $this->configure('Terrasse', [6])->assertOk();
        }
    }

    public function test_an_unknown_space_is_not_found(): void
    {
        $this->actingAsRole('admin');
        $this->makeTable('1', 'Terrasse');

        $this->configure('Rooftop', [4])->assertNotFound();
    }

    public function test_invalid_payloads_are_refused(): void
    {
        $this->actingAsRole('admin');
        $table = $this->makeTable('1', 'Terrasse');

        foreach ([
            ['tables' => [['capacity' => 4]]],
            ['space' => 'Terrasse'],
            ['space' => 'Terrasse', 'tables' => []],
            ['space' => 'Terrasse', 'tables' => [['capacity' => 0]]],
            ['space' => 'Terrasse', 'tables' => [['capacity' => 21]]],
            ['space' => 'Terrasse', 'tables' => [['capacity' => 'abc']]],
        ] as $payload) {
            $this->putJson('/api/tables/spaces/config', $payload)->assertStatus(422);
        }

        $this->assertSame(4, $table->fresh()->capacity);
    }

    public function test_another_restaurant_space_with_the_same_name_is_untouched(): void
    {
        $other = Restaurant::factory()->create();
        $theirs = $this->makeTable('1', 'Terrasse', [], $other);

        $this->actingAsRole('admin');
        $this->makeTable('1', 'Terrasse');

        $this->configure('Terrasse', [8, 8])->assertOk();

        $this->assertSame(4, $theirs->fresh()->capacity);
        $this->assertSame(1, Table::where('restaurant_id', $other->id)->count());
     }
}
