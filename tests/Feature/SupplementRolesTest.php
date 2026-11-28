<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\RestaurantSupplement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplementRolesTest extends TestCase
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

    private function supplement(string $name): RestaurantSupplement
    {
        return RestaurantSupplement::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'name' => $name,
            'price_delta' => 500,
            'is_available' => true,
        ]);
    }

    public function test_waiter_cashier_and_kitchen_cannot_create_or_delete_a_supplement(): void
    {
        foreach (['waiter', 'cashier', 'kitchen'] as $role) {
            $supplement = $this->supplement("Sauce {$role}");
            $this->actingAsRole($role);

            $this->postJson('/api/supplements', ['name' => "Nouveau {$role}", 'price_delta' => 500])
                ->assertForbidden();
            $this->assertFalse(
                RestaurantSupplement::where('name', "Nouveau {$role}")->exists(),
                "rôle {$role}"
            );

            $this->deleteJson("/api/supplements/{$supplement->id}")->assertForbidden();
            $this->assertNotNull(RestaurantSupplement::find($supplement->id), "rôle {$role}");
        }
    }

    public function test_manager_and_admin_can_create_and_delete_a_supplement(): void
    {
        foreach (['manager', 'admin'] as $role) {
            $supplement = $this->supplement("Sauce {$role}");
            $this->actingAsRole($role);

            $this->postJson('/api/supplements', ['name' => "Nouveau {$role}", 'price_delta' => 500])
                ->assertCreated();

            $this->deleteJson("/api/supplements/{$supplement->id}")->assertNoContent();
            $this->assertNull(RestaurantSupplement::find($supplement->id), "rôle {$role}");
        }
    }

    public function test_reading_the_supplements_is_open_to_four_roles_but_not_to_the_cook(): void
    {
        $this->supplement('Sauce verte');

        foreach (['admin', 'manager', 'cashier', 'waiter'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/supplements')->assertOk()->assertJsonCount(1, 'data');
        }

        $this->actingAsRole('kitchen');
        $this->getJson('/api/supplements')->assertForbidden();
    }
}
