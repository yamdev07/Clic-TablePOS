<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ActivityCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockIngredientTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
    }

    private function actAs(string $role, ?Restaurant $restaurant = null): User
    {
        $user = User::factory()->create([
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'role' => $role,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function makeIngredient(array $attributes = [], ?Restaurant $restaurant = null): StockIngredient
    {
        return StockIngredient::factory()->create(array_merge([
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
        ], $attributes));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Riz parfumé',
            'category' => 'Épicerie & Céréales',
            'unit' => 'kg',
            'quantity' => 10,
            'min_threshold' => 4,
            'preferred_supplier' => 'Sodigros',
        ], $overrides);
    }

    public function test_only_admin_and_manager_can_use_the_stock(): void
    {
        foreach (['waiter', 'kitchen', 'cashier'] as $role) {
            $this->actAs($role);

            $this->getJson('/api/stock/ingredients')->assertForbidden();
            $this->postJson('/api/stock/ingredients', $this->payload())->assertForbidden();
        }

        foreach (['admin', 'manager'] as $role) {
            $this->actAs($role);

            $this->getJson('/api/stock/ingredients')->assertOk();
        }

        $this->assertSame(0, StockIngredient::count());
    }

    public function test_an_ingredient_is_created_with_its_initial_stock_movement(): void
    {
        $this->actAs('admin');

        $response = $this->postJson('/api/stock/ingredients', $this->payload())
            ->assertCreated()
            ->assertJsonPath('name', 'Riz parfumé')
            ->assertJsonPath('unit', 'kg')
            ->assertJsonPath('status', 'ok');

        $this->assertEquals(10, $response->json('quantity'));
        $this->assertEquals(4, $response->json('min_threshold'));

        $movements = StockMovement::where('stock_ingredient_id', $response->json('id'))->get();

        $this->assertCount(1, $movements);
        $this->assertSame('restock', $movements[0]->type);
        $this->assertEquals(10, $movements[0]->delta);
        $this->assertEquals(0, $movements[0]->quantity_before);
        $this->assertEquals(10, $movements[0]->quantity_after);
        $this->assertSame('admin', $movements[0]->performed_by_role);
    }

    public function test_no_movement_is_recorded_without_an_initial_quantity(): void
    {
        $this->actAs('manager');

        $this->postJson('/api/stock/ingredients', $this->payload(['quantity' => 0]))
            ->assertCreated()
            ->assertJsonPath('status', 'out');

        $this->assertSame(0, StockMovement::count());
    }

    public function test_the_status_follows_the_stock_and_the_threshold(): void
    {
        $cases = [
            [0, 3, 'out'],
            [0, 0, 'out'],
            [1, 3, 'low'],
            [3, 3, 'low'],
            [3.001, 3, 'ok'],
            [1, 0, 'ok'],
        ];

        foreach ($cases as [$quantity, $threshold, $expected]) {
            $ingredient = new StockIngredient(['quantity' => $quantity, 'min_threshold' => $threshold]);

            $this->assertSame($expected, $ingredient->status, "{$quantity} / {$threshold}");
        }
    }

    public function test_invalid_data_is_refused_with_french_messages(): void
    {
        $this->actAs('admin');

        $this->postJson('/api/stock/ingredients', $this->payload(['name' => '']))
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', "Le nom de l'ingrédient est obligatoire.");

        $this->postJson('/api/stock/ingredients', $this->payload(['unit' => 'tonne']))
            ->assertStatus(422)
            ->assertJsonPath('errors.unit.0', "Cette unité n'existe pas.");

        $this->postJson('/api/stock/ingredients', $this->payload(['quantity' => -1]))
            ->assertStatus(422)
            ->assertJsonPath('errors.quantity.0', 'La quantité ne peut pas être négative.');

        $this->postJson('/api/stock/ingredients', $this->payload(['min_threshold' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['min_threshold']);

        $this->postJson('/api/stock/ingredients', $this->payload(['name' => str_repeat('a', 101)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $this->assertSame(0, StockIngredient::count());
    }

    public function test_a_name_already_used_in_the_restaurant_is_refused(): void
    {
        $this->actAs('admin');
        $this->makeIngredient(['name' => 'Riz parfumé']);

        $this->postJson('/api/stock/ingredients', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Un ingrédient porte déjà ce nom.');

        $this->assertSame(1, StockIngredient::count());
    }

    public function test_another_restaurant_can_use_the_same_name(): void
    {
        $other = Restaurant::factory()->create();
        $this->makeIngredient(['name' => 'Riz parfumé'], $other);
        $this->actAs('admin');

        $this->postJson('/api/stock/ingredients', $this->payload())->assertCreated();
    }

    public function test_the_name_of_an_archived_ingredient_can_be_reused(): void
    {
        $this->actAs('admin');
        $this->makeIngredient(['name' => 'Riz parfumé'])->delete();

        $this->postJson('/api/stock/ingredients', $this->payload())->assertCreated();
    }

    public function test_an_ingredient_can_be_renamed_and_its_threshold_changed(): void
    {
        $this->actAs('manager');
        $ingredient = $this->makeIngredient([
            'name' => 'Riz',
            'unit' => 'kg',
            'quantity' => 10,
            'min_threshold' => 2,
        ]);

        $this->putJson("/api/stock/ingredients/{$ingredient->id}", [
            'name' => 'Riz basmati',
            'category' => null,
            'min_threshold' => 6,
            'preferred_supplier' => 'Marché Adjamé',
            'unit' => 'g',
            'quantity' => 999,
        ])->assertOk()->assertJsonPath('name', 'Riz basmati');

        $fresh = $ingredient->fresh();

        $this->assertSame('Riz basmati', $fresh->name);
        $this->assertNull($fresh->category);
        $this->assertEquals(6, $fresh->min_threshold);
        $this->assertSame('Marché Adjamé', $fresh->preferred_supplier);
        $this->assertSame('kg', $fresh->unit);
        $this->assertEquals(10, $fresh->quantity);
    }

    public function test_an_ingredient_keeps_its_own_name_but_cannot_take_another_one(): void
    {
        $this->actAs('admin');
        $this->makeIngredient(['name' => 'Huile']);
        $riz = $this->makeIngredient(['name' => 'Riz']);

        $this->putJson("/api/stock/ingredients/{$riz->id}", ['name' => 'Riz', 'min_threshold' => 3])->assertOk();

        $this->putJson("/api/stock/ingredients/{$riz->id}", ['name' => 'Huile'])
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Un ingrédient porte déjà ce nom.');

        $this->assertSame('Riz', $riz->fresh()->name);
    }

    public function test_another_restaurant_cannot_touch_an_ingredient(): void
    {
        $other = Restaurant::factory()->create();
        $foreign = $this->makeIngredient(['name' => 'Farine'], $other);
        $this->actAs('admin');

        $this->putJson("/api/stock/ingredients/{$foreign->id}", ['name' => 'Piraté'])->assertNotFound();
        $this->deleteJson("/api/stock/ingredients/{$foreign->id}")->assertNotFound();

        $this->assertSame('Farine', $foreign->fresh()->name);
        $this->assertNull($foreign->fresh()->deleted_at);
    }

    public function test_the_list_only_holds_the_ingredients_of_the_restaurant_in_alphabetical_order(): void
    {
        $other = Restaurant::factory()->create();
        $this->makeIngredient(['name' => 'Autre'], $other);
        $this->makeIngredient(['name' => 'Tomate']);
        $this->makeIngredient(['name' => 'Ail']);
        $this->actAs('manager');

        $response = $this->getJson('/api/stock/ingredients')->assertOk();

        $this->assertSame(['Ail', 'Tomate'], collect($response->json('data'))->pluck('name')->all());
        $this->assertArrayNotHasKey('restaurant_id', $response->json('data.0'));
        $this->assertContains($response->json('data.0.status'), ['ok', 'low', 'out']);
    }

    public function test_deleting_archives_the_ingredient_and_keeps_its_history(): void
    {
        $this->actAs('admin');

        $id = $this->postJson('/api/stock/ingredients', $this->payload())->json('id');

        DB::table('stock_recipe_lines')->insert([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'menu_item_id' => (string) Str::uuid(),
            'stock_ingredient_id' => $id,
            'quantity' => 0.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->deleteJson("/api/stock/ingredients/{$id}")->assertNoContent();

        $this->assertSoftDeleted('stock_ingredients', ['id' => $id]);
        $this->assertSame(0, DB::table('stock_recipe_lines')->where('stock_ingredient_id', $id)->count());
        $this->assertSame(1, StockMovement::where('stock_ingredient_id', $id)->count());
        $this->assertSame([], $this->getJson('/api/stock/ingredients')->json('data'));
    }

    public function test_stock_actions_are_logged_in_the_stock_category(): void
    {
        $this->actAs('admin');

        $id = $this->postJson('/api/stock/ingredients', $this->payload())->json('id');
        $this->putJson("/api/stock/ingredients/{$id}", ['min_threshold' => 5])->assertOk();
        $this->deleteJson("/api/stock/ingredients/{$id}")->assertNoContent();

        $actions = ActivityLog::where('restaurant_id', $this->restaurant->id)
            ->where('action', 'like', 'stock.%')
            ->pluck('action')
            ->all();

        sort($actions);

        $this->assertSame(
            ['stock.ingredient_created', 'stock.ingredient_deleted', 'stock.ingredient_updated'],
            $actions
        );
        $this->assertSame('Stock', ActivityCatalog::categoryOf('stock.ingredient_created'));
        $this->assertContains('Stock', ActivityCatalog::CATEGORIES);
    }
}
