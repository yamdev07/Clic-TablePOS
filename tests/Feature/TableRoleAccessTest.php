<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableRoleAccessTest extends TestCase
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

    private function makeTable(string $number = '1'): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'number' => $number,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    public function test_only_admin_and_manager_can_create_a_table(): void
    {
        foreach (['admin', 'manager'] as $role) {
            $this->actingAsRole($role);
            $this->postJson('/api/tables', ['number' => "ok-{$role}", 'capacity' => 4])->assertCreated();
        }

        foreach (['waiter', 'cashier', 'kitchen'] as $role) {
            $this->actingAsRole($role);
            $this->postJson('/api/tables', ['number' => "no-{$role}", 'capacity' => 4])->assertForbidden();
            $this->assertDatabaseMissing('tables', ['number' => "no-{$role}"]);
        }
    }

    public function test_only_admin_and_manager_can_update_a_table(): void
    {
        $table = $this->makeTable();

        foreach (['admin', 'manager'] as $role) {
            $this->actingAsRole($role);
            $this->putJson("/api/tables/{$table->id}", ['capacity' => 6])->assertOk();
        }

               $table->refresh()->update(['capacity' => 4]);

        foreach (['waiter', 'cashier', 'kitchen'] as $role) {
            $this->actingAsRole($role);
            $this->putJson("/api/tables/{$table->id}", ['capacity' => 8])->assertForbidden();
            $this->assertSame(4, $table->fresh()->capacity);
        }
    }

    public function test_only_admin_and_manager_can_delete_a_table(): void
    {
        foreach (['waiter', 'cashier', 'kitchen'] as $i => $role) {
            $table = $this->makeTable("f{$i}");
            $this->actingAsRole($role);
            $this->deleteJson("/api/tables/{$table->id}")->assertForbidden();
            $this->assertDatabaseHas('tables', ['id' => $table->id]);
        }

        foreach (['admin', 'manager'] as $i => $role) {
            $table = $this->makeTable("o{$i}");
            $this->actingAsRole($role);
            $this->deleteJson("/api/tables/{$table->id}")->assertNoContent();
                     $this->assertSoftDeleted('tables', ['id' => $table->id]);
        }
    }

    public function test_admin_manager_and_waiter_can_change_the_status(): void
    {
        foreach (['admin', 'manager', 'waiter'] as $role) {
            $table = $this->makeTable("s-{$role}");
            $this->actingAsRole($role);
            $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'dirty'])->assertOk();
            $this->assertSame('dirty', $table->fresh()->status);
        }
    }

    public function test_cashier_and_kitchen_cannot_change_the_status(): void
    {
        foreach (['cashier', 'kitchen'] as $role) {
            $table = $this->makeTable("n-{$role}");
            $this->actingAsRole($role);
            $this->patchJson("/api/tables/{$table->id}/status", ['status' => 'dirty'])->assertForbidden();
            $this->assertSame('free', $table->fresh()->status);
        }
    }
}
