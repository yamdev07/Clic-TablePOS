<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\StockIngredient;
use App\Models\StockRecipeLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockRecipeTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private MenuItem $dish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->dish = MenuItem::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'name' => 'Yassa',
        ]);
    }

    private function actAs(string $role): User
    {
        $user = User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => $role,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function ingredient(array $attributes = [], ?Restaurant $restaurant = null): StockIngredient
    {
        return StockIngredient::factory()->create(array_merge([
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
        ], $attributes));
    }

    private function save(array $lines, ?MenuItem $dish = null)
    {
        $dish ??= $this->dish;

        return $this->putJson("/api/stock/recipes/{$dish->id}", ['lines' => $lines]);
    }

    private function line(StockIngredient $ingredient, float $quantity): array
    {
        return ['stock_ingredient_id' => $ingredient->id, 'quantity' => $quantity];
    }

    public function test_only_admin_and_manager_can_read_and_save_recipes(): void
    {
        $riz = $this->ingredient(['name' => 'Riz']);

        foreach (['waiter', 'kitchen', 'cashier'] as $role) {
            $this->actAs($role);

            $this->getJson('/api/stock/recipes')->assertForbidden();
            $this->save([$this->line($riz, 0.5)])->assertForbidden();
        }

        $this->assertSame(0, StockRecipeLine::count());

        foreach (['admin', 'manager'] as $role) {
            $this->actAs($role);

            $this->getJson('/api/stock/recipes')->assertOk();
        }
    }

    public function test_a_recipe_is_saved_then_replaced_then_emptied(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'unit' => 'kg', 'quantity' => 10]);
        $huile = $this->ingredient(['name' => 'Huile', 'unit' => 'L', 'quantity' => 3]);
        $this->actAs('admin');

        $response = $this->save([$this->line($riz, 0.35), $this->line($huile, 0.1)])
            ->assertOk()
            ->assertJsonPath('menu_item_id', $this->dish->id);

        $this->assertCount(2, $response->json('lines'));
        $this->assertSame(28, $response->json('max_portions'));
        $this->assertSame(2, StockRecipeLine::count());

        $this->save([$this->line($riz, 0.5)])->assertOk();

        $this->assertSame(1, StockRecipeLine::count());
        $this->assertEquals(0.5, StockRecipeLine::first()->quantity);

        $this->save([])
            ->assertOk()
            ->assertJsonPath('max_portions', null)
            ->assertJsonPath('lines', []);

        $this->assertSame(0, StockRecipeLine::count());
    }

    public function test_the_portions_left_are_exact_and_follow_the_scarcest_ingredient(): void
    {
        $this->actAs('manager');

        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 0.7]);
        $this->assertSame(7, $this->save([$this->line($riz, 0.1)])->json('max_portions'));

        $huile = $this->ingredient(['name' => 'Huile', 'quantity' => 0]);
        $this->assertSame(0, $this->save([$this->line($riz, 0.1), $this->line($huile, 0.1)])->json('max_portions'));
    }

    public function test_invalid_recipes_are_refused_with_french_messages(): void
    {
        $riz = $this->ingredient(['name' => 'Riz']);
        $archived = $this->ingredient(['name' => 'Ancien']);
        $archived->delete();
        $foreign = $this->ingredient(['name' => 'Étranger'], Restaurant::factory()->create());
        $this->actAs('admin');

        $errors = $this->save([$this->line($riz, 0)])->assertStatus(422)->json('errors');
        $this->assertSame('La quantité par plat doit être supérieure à 0.', $errors['lines.0.quantity'][0]);

        $errors = $this->save([$this->line($riz, 1), $this->line($riz, 2)])->assertStatus(422)->json('errors');
        $this->assertContains(
            "Un ingrédient ne peut apparaître qu'une fois dans la recette.",
            collect($errors)->flatten()->all()
        );

        foreach ([$foreign, $archived] as $unusable) {
            $errors = $this->save([$this->line($unusable, 1)])->assertStatus(422)->json('errors');
            $this->assertSame("Cet ingrédient n'existe pas dans votre stock.", $errors['lines.0.stock_ingredient_id'][0]);
        }

        $this->putJson("/api/stock/recipes/{$this->dish->id}", [])
            ->assertStatus(422)
            ->assertJsonPath('errors.lines.0', 'La liste des ingrédients est obligatoire.');

        $this->assertSame(0, StockRecipeLine::count());
    }

    public function test_a_dish_of_another_restaurant_cannot_get_a_recipe(): void
    {
        $other = Restaurant::factory()->create();
        $foreignDish = MenuItem::factory()->create(['restaurant_id' => $other->id]);
        $riz = $this->ingredient(['name' => 'Riz']);
        $this->actAs('admin');

        $this->save([$this->line($riz, 1)], $foreignDish)->assertNotFound();

        $this->assertSame(0, StockRecipeLine::count());
    }

    public function test_the_recipe_list_only_holds_the_dishes_of_the_restaurant_that_have_one(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 10]);
        $other = Restaurant::factory()->create();
        $foreignDish = MenuItem::factory()->create(['restaurant_id' => $other->id]);
        $foreignIngredient = $this->ingredient(['name' => 'Farine'], $other);
        StockRecipeLine::create([
            'restaurant_id' => $other->id,
            'menu_item_id' => $foreignDish->id,
            'stock_ingredient_id' => $foreignIngredient->id,
            'quantity' => 1,
        ]);
        $this->actAs('admin');
        $this->save([$this->line($riz, 0.5)])->assertOk();

        $data = $this->getJson('/api/stock/recipes')->assertOk()->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($this->dish->id, $data[0]['menu_item_id']);
        $this->assertSame('Riz', $data[0]['lines'][0]['ingredient_name']);
        $this->assertSame(20, $data[0]['max_portions']);
    }

    public function test_the_ingredient_list_exposes_the_remaining_preparations(): void
    {
        $riz = $this->ingredient(['name' => 'Riz', 'quantity' => 10]);
        $this->ingredient(['name' => 'Sel', 'quantity' => 5]);
        $second = MenuItem::factory()->create(['restaurant_id' => $this->restaurant->id]);
        $this->actAs('admin');

        $this->save([$this->line($riz, 0.35)])->assertOk();
        $this->save([$this->line($riz, 1)], $second)->assertOk();

        $data = collect($this->getJson('/api/stock/ingredients')->assertOk()->json('data'));

        $linked = $data->firstWhere('name', 'Riz');
        $this->assertSame(2, $linked['recipes_count']);
        $this->assertSame(10, $linked['preparations_min']);
        $this->assertSame(28, $linked['preparations_max']);

        $free = $data->firstWhere('name', 'Sel');
        $this->assertSame(0, $free['recipes_count']);
        $this->assertNull($free['preparations_min']);
        $this->assertNull($free['preparations_max']);
    }

    public function test_saving_a_recipe_is_logged(): void
    {
        $riz = $this->ingredient(['name' => 'Riz']);
        $this->actAs('manager');

        $this->save([$this->line($riz, 0.5)])->assertOk();

        $this->assertTrue(
            ActivityLog::where('restaurant_id', $this->restaurant->id)
                ->where('action', 'stock.recipe_updated')
                ->exists()
        );
    }
}
