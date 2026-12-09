<?php

namespace Tests\Feature;

use App\Models\CollectionRequest;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableArchiveTest extends TestCase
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

    private function makeTable(string $number, array $extra = []): Table
    {
        return Table::create(array_merge([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => $number,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ], $extra));
    }

    private function makeOrder(Table $table, string $status): Order
    {
        return Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'status' => $status,
        ]);
    }

    public function test_the_history_keeps_the_table_number_after_the_table_is_archived(): void
    {
        $table = $this->makeTable('7');
        $order = $this->makeOrder($table, 'paid');

        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $this->assertSoftDeleted('tables', ['id' => $table->id]);
        $fresh = Order::find($order->id);
        $this->assertSame($table->id, $fresh->table_id);
        $this->assertSame('7', $fresh->table->number);
    }

    public function test_the_collection_request_relation_also_reaches_archived_tables(): void
    {
        $this->assertStringNotContainsString('deleted_at', (new CollectionRequest)->table()->toSql());
        $this->assertStringNotContainsString('deleted_at', (new Order)->table()->toSql());
    }

    public function test_an_archived_table_disappears_from_the_plan_and_from_its_route(): void
    {
        $table = $this->makeTable('1');
        $other = $this->makeTable('2');

        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $ids = collect($this->getJson('/api/tables')->assertOk()->json())->pluck('id')->all();
        $this->assertSame([$other->id], $ids);

        $layoutIds = collect($this->getJson('/api/tables/layout')->assertOk()->json())->pluck('id')->all();
        $this->assertSame([$other->id], $layoutIds);

        $this->getJson("/api/tables/{$table->id}")->assertNotFound();
    }

    public function test_a_table_with_an_unfinished_order_is_not_archived(): void
    {
        foreach (['open', 'in_progress', 'served'] as $i => $status) {
            $table = $this->makeTable("u{$i}");
            $this->makeOrder($table, $status);

            $this->deleteJson("/api/tables/{$table->id}")->assertStatus(422);

            $this->assertNotSoftDeleted('tables', ['id' => $table->id]);
        }
    }

       public function test_the_number_of_an_archived_table_can_be_reused(): void
    {
        $table = $this->makeTable('5');
        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $this->postJson('/api/tables', ['number' => '5', 'capacity' => 4])->assertCreated();
    }

    public function test_a_new_space_starts_at_one_even_after_archived_tables(): void
    {
        $this->makeTable('1');
        $archived = $this->makeTable('9');
        $this->deleteJson("/api/tables/{$archived->id}")->assertNoContent();

        $response = $this->postJson('/api/tables/spaces', ['name' => 'Terrasse', 'table_count' => 2])->assertCreated();

        $this->assertSame(['1', '2'], collect($response->json('tables'))->pluck('number')->all());
    }

    public function test_the_space_configuration_reuses_the_number_of_an_archived_table(): void
    {
        $this->makeTable('1', ['space' => 'Terrasse']);
        $archived = $this->makeTable('2', ['space' => 'Terrasse']);
        $this->deleteJson("/api/tables/{$archived->id}")->assertNoContent();

        $response = $this->putJson('/api/tables/spaces/config', [
            'space' => 'Terrasse',
            'tables' => [['capacity' => 4], ['capacity' => 4]],
        ])->assertOk();

        $this->assertSame(['1', '2'], collect($response->json('tables'))->pluck('number')->all());
    }

    public function test_a_free_table_with_finished_orders_can_be_removed_by_the_space_configuration(): void
    {
        $this->makeTable('1', ['space' => 'Terrasse']);
        $drop = $this->makeTable('2', ['space' => 'Terrasse']);
        $order = $this->makeOrder($drop, 'paid');

        $this->putJson('/api/tables/spaces/config', [
            'space' => 'Terrasse',
            'tables' => [['capacity' => 4]],
        ])->assertOk();

        $this->assertSoftDeleted('tables', ['id' => $drop->id]);
        $this->assertSame('2', Order::find($order->id)->table->number);
    }
}
