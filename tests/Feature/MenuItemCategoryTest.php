<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MenuItemCategoryTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->category = Category::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurant->id,
            'name' => 'Entrées',
            'slug' => 'entrees-'.Str::random(4),
            'display_order' => 0,
            'is_active' => true,
        ]);
        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => 'manager',
        ]));
    }

    public function test_a_dish_created_in_json_keeps_its_category(): void
    {
        $this->postJson('/api/menu', [
            'name' => 'Eau',
            'price' => 500,
            'category_id' => $this->category->id,
        ])->assertCreated();

        $this->assertDatabaseHas('menu_items', [
            'name' => 'Eau',
            'category_id' => $this->category->id,
        ]);
    }

    public function test_a_dish_created_with_an_image_keeps_its_category(): void
    {
        Storage::fake('public');

        $this->post('/api/menu', [
            'name' => 'Poisson',
            'price' => 4500,
            'category_id' => $this->category->id,
            'image' => UploadedFile::fake()->image('poisson.jpg', 600, 400),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertDatabaseHas('menu_items', [
            'name' => 'Poisson',
            'category_id' => $this->category->id,
        ]);
    }

    public function test_a_new_dish_appears_in_the_menu_list(): void
    {
        $this->postJson('/api/menu', [
            'name' => 'Eau',
            'price' => 500,
            'category_id' => $this->category->id,
        ])->assertCreated();

        $names = collect($this->getJson('/api/menu')->assertOk()->json())
            ->flatMap(fn ($category) => collect($category['menu_items'])->pluck('name'))
            ->all();

        $this->assertContains('Eau', $names);
    }
}
