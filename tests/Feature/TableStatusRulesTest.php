<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableStatusRulesTest extends TestCase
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

    private function makeTable(string $status, ?string $currentOrderId = null, string $number = '1'): Table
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

    public function test_a_table_cannot_be_set_to_occupied_by_hand(): void
    {
        $table = $this->makeTable('free');

        $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'occupied'])
            ->assertStatus(422);

        $this->assertSame('free', $table->fresh()->status);
    }

    public function test_a_table_with_a_current_order_keeps_its_status(): void
    {
        $orderId = (string) Str::uuid();
        $table = $this->makeTable('occupied', $orderId);

        foreach (['free', 'reserved', 'dirty'] as $status) {
            $this->patchJson("/api/tables/{$table->id}/status", ['status' => $status])
                ->assertStatus(422);
        }

        $fresh = $table->fresh();
        $this->assertSame('occupied', $fresh->status);
        $this->assertSame($orderId, $fresh->current_order_id);
    }

    public function test_an_occupied_table_without_order_can_be_freed(): void
    {
        $table = $this->makeTable('occupied');

        $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'free'])->assertOk();

        $this->assertSame('free', $table->fresh()->status);
    }

    public function test_free_reserved_and_dirty_still_move_between_each_other(): void
    {
        $table = $this->makeTable('free');

        foreach (['reserved', 'dirty', 'free'] as $status) {
            $this->patchJson("/api/tables/{$table->id}/status", ['status' => $status])->assertOk();
            $this->assertSame($status, $table->fresh()->status);
        }
    }

    public function test_asking_for_the_current_status_changes_nothing(): void
    {
        $table = $this->makeTable('occupied', (string) Str::uuid());

        $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'occupied'])->assertOk();
    }
}
