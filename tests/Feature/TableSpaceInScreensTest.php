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

class TableSpaceInScreensTest extends TestCase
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

    private function makeOrder(string $space, string $status = 'in_progress', string $number = '1'): array
    {
        $table = Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => $number,
            'space' => $space,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);

        $order = Order::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'status' => $status,
        ]);

        return [$table, $order];
    }

    public function test_the_dashboard_recent_orders_carry_the_table_space(): void
    {
        $this->makeOrder('Terrasse');

        $row = $this->getJson('/api/dashboard')->assertOk()->json('recent_orders.0');

        $this->assertSame('1', $row['table_number']);
        $this->assertSame('Terrasse', $row['table_space']);
    }

    public function test_the_orders_list_carries_the_table_space(): void
    {
        [, $order] = $this->makeOrder('Jardin');

        $json = $this->getJson('/api/orders')->assertOk()->json();
        $rows = collect($json['data'] ?? $json);
        $row = $rows->firstWhere('id', $order->id);

        $this->assertNotNull($row);
        $this->assertSame('Jardin', $row['table']['space']);
        $this->assertSame('1', $row['table']['number']);
    }

    public function test_the_space_stays_readable_after_the_table_is_archived(): void
    {
        [$table] = $this->makeOrder('Terrasse', 'paid');

        $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();

        $row = $this->getJson('/api/dashboard')->assertOk()->json('recent_orders.0');

        $this->assertSame('1', $row['table_number']);
        $this->assertSame('Terrasse', $row['table_space']);
    }
}
