<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableFreeStatusTest extends TestCase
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

    private function makeTable(string $status, ?string $currentOrderId): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => '1',
            'capacity' => 4,
            'status' => $status,
            'current_order_id' => $currentOrderId,
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    public function test_freeing_a_table_clears_the_current_order_pointer(): void
    {
        $table = $this->makeTable('occupied', (string) Str::uuid());

        $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'free'])->assertOk();

        $fresh = $table->fresh();
        $this->assertSame('free', $fresh->status);
        $this->assertNull($fresh->current_order_id);
    }

    public function test_other_statuses_keep_the_current_order_pointer(): void
    {
        $orderId = (string) Str::uuid();
        $table = $this->makeTable('occupied', $orderId);

        $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'reserved'])->assertOk();

        $this->assertSame($orderId, $table->fresh()->current_order_id);
    }
}
