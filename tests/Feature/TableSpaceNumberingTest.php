<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableSpaceNumberingTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->admin = User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => 'admin',
        ]);
        Sanctum::actingAs($this->admin);
    }

    private function makeTable(string $number, string $space): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => $number,
            'space' => $space,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    public function test_a_new_space_starts_at_one_whatever_the_other_spaces_hold(): void
    {
        $this->makeTable('1', 'Salle principale');
        $this->makeTable('14', 'Salle principale');

        $response = $this->postJson('/api/tables/spaces', ['name' => 'Terrasse', 'table_count' => 3])->assertCreated();

        $this->assertSame(['1', '2', '3'], collect($response->json('tables'))->pluck('number')->all());
        $this->assertSame(2, Table::where('number', '1')->count());
    }

    public function test_deleting_every_table_of_a_space_then_recreating_it_starts_at_one(): void
    {
        $first = $this->postJson('/api/tables/spaces', ['name' => 'Jardin', 'table_count' => 3])->assertCreated();

        foreach ($first->json('tables') as $table) {
            $this->deleteJson("/api/tables/{$table['id']}")->assertNoContent();
        }

        $second = $this->postJson('/api/tables/spaces', ['name' => 'Jardin', 'table_count' => 2])->assertCreated();

        $this->assertSame(['1', '2'], collect($second->json('tables'))->pluck('number')->all());
        $this->assertSame(5, Table::withTrashed()->where('space', 'Jardin')->count());
    }

    public function test_a_deleted_number_can_be_reused_in_the_same_space(): void
    {
        $table = $this->makeTable('5', 'Terrasse');
        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $this->postJson('/api/tables', ['number' => '5', 'space' => 'Terrasse', 'capacity' => 4])->assertCreated();
    }

    public function test_the_number_stays_unique_inside_a_space_only(): void
    {
        $this->makeTable('5', 'Terrasse');

        $this->postJson('/api/tables', ['number' => '5', 'space' => 'Terrasse', 'capacity' => 4])->assertStatus(422);
        $this->postJson('/api/tables', ['number' => '5', 'space' => 'Jardin', 'capacity' => 4])->assertCreated();
    }

    public function test_the_configuration_continues_after_the_highest_number_of_the_space(): void
    {
        $this->makeTable('14', 'Salle principale');
        $this->makeTable('1', 'Terrasse');
        $this->makeTable('2', 'Terrasse');

        $response = $this->putJson('/api/tables/spaces/config', [
            'space' => 'Terrasse',
            'tables' => [['capacity' => 4], ['capacity' => 4], ['capacity' => 4]],
        ])->assertOk();

        $this->assertSame(['1', '2', '3'], collect($response->json('tables'))->pluck('number')->all());
    }

    public function test_the_configuration_reuses_a_number_freed_by_a_deletion(): void
    {
        $this->makeTable('1', 'Terrasse');
        $this->makeTable('2', 'Terrasse');
        $last = $this->makeTable('3', 'Terrasse');
        $this->deleteJson("/api/tables/{$last->id}")->assertNoContent();

        $response = $this->putJson('/api/tables/spaces/config', [
            'space' => 'Terrasse',
            'tables' => [['capacity' => 4], ['capacity' => 4], ['capacity' => 4]],
        ])->assertOk();

        $this->assertSame(['1', '2', '3'], collect($response->json('tables'))->pluck('number')->all());
    }

    public function test_an_old_order_keeps_pointing_to_the_archived_table_not_to_its_replacement(): void
    {
        $old = $this->makeTable('1', 'Jardin');
        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $old->id,
            'user_id' => $this->admin->id,
            'status' => 'paid',
        ]);

        $this->deleteJson("/api/tables/{$old->id}")->assertNoContent();
        $new = $this->postJson('/api/tables', ['number' => '1', 'space' => 'Jardin', 'capacity' => 4])
            ->assertCreated()->json();

        $this->assertNotSame($old->id, $new['id']);
        $fresh = Order::find($order->id);
        $this->assertSame($old->id, $fresh->table->id);
        $this->assertSame('1', $fresh->table->number);
    }
}
