<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableDeleteRulesTest extends TestCase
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

    private function makeTable(string $number, string $status = 'free', ?string $currentOrderId = null): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => $number,
            'capacity' => 4,
            'status' => $status,
            'current_order_id' => $currentOrderId,
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    public function test_a_free_table_without_orders_is_deleted(): void
    {
        $table = $this->makeTable('1');

        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $this->assertDatabaseMissing('tables', ['id' => $table->id]);
    }

    public function test_reserved_and_dirty_tables_cannot_be_deleted(): void
    {
        foreach (['reserved', 'dirty'] as $i => $status) {
            $table = $this->makeTable("r{$i}", $status);

            $this->deleteJson("/api/tables/{$table->id}")->assertStatus(422);

            $this->assertDatabaseHas('tables', ['id' => $table->id]);
        }
    }

    public function test_a_table_with_a_current_order_cannot_be_deleted(): void
    {
        $table = $this->makeTable('1', 'occupied', (string) Str::uuid());

        $this->deleteJson("/api/tables/{$table->id}")->assertStatus(422);

        $this->assertDatabaseHas('tables', ['id' => $table->id]);
    }

    public function test_a_free_table_still_pointing_to_an_order_cannot_be_deleted(): void
    {
        $table = $this->makeTable('1', 'free', (string) Str::uuid());

        $this->deleteJson("/api/tables/{$table->id}")->assertStatus(422);

        $this->assertDatabaseHas('tables', ['id' => $table->id]);
    }
}
