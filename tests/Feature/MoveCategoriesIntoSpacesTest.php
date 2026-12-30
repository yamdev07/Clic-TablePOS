<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuSpace;
use App\Models\Restaurant;
use App\Observers\RestaurantObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MoveCategoriesIntoSpacesTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(string $file): void
    {
        (require database_path("migrations/{$file}.php"))->up();
    }

    private function migrateData(): void
    {
        $this->migrate('2026_12_29_000002_move_categories_into_spaces');
    }

    private function legacyRestaurant(): Restaurant
    {
        $restaurant = Restaurant::factory()->create();
        (new RestaurantObserver)->ensureDefaultCategories($restaurant);

        return $restaurant;
    }

    private function dishIn(Restaurant $restaurant, string $slug): MenuItem
    {
        return MenuItem::factory()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => Category::where('restaurant_id', $restaurant->id)->where('slug', $slug)->value('id'),
        ]);
    }

    public function test_grills_are_merged_and_drinks_stay_in_the_restaurant(): void
    {
        $restaurant = $this->legacyRestaurant();
        $grill = $this->dishIn($restaurant, 'grillades');
        $drink = $this->dishIn($restaurant, 'boissons');

        $this->migrateData();

        $this->assertSame('Plats Principaux', $grill->fresh()->category->name);
        $this->assertSame('Boissons', $drink->fresh()->category->name);
        $this->assertSame(2, MenuItem::where('restaurant_id', $restaurant->id)->count());
        $this->assertSame(['Restaurant'], MenuSpace::where('restaurant_id', $restaurant->id)->pluck('name')->all());
    }

    public function test_the_restaurant_space_gets_its_four_categories(): void
    {
        $restaurant = $this->legacyRestaurant();

        $this->migrateData();

        $this->assertSame(
            ['Entrées', 'Plats Principaux', 'Desserts', 'Boissons'],
            Category::where('restaurant_id', $restaurant->id)->orderBy('display_order')->pluck('name')->all()
        );
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        $restaurant = $this->legacyRestaurant();
        $ids = fn () => Category::where('restaurant_id', $restaurant->id)->orderBy('id')->pluck('id')->all();

        $this->migrateData();
        $before = $ids();
        $this->migrateData();

        $this->assertSame($before, $ids());
    }

    public function test_drinks_are_added_once_to_an_existing_restaurant_space(): void
    {
        $restaurant = Restaurant::factory()->create();
        $space = MenuSpace::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $restaurant->id,
            'name' => 'Salle',
            'type' => 'restaurant',
        ]);

        $this->migrate('2026_12_30_000001_add_drinks_to_restaurant_spaces');
        $this->migrate('2026_12_30_000001_add_drinks_to_restaurant_spaces');

        $this->assertSame(1, Category::where('menu_space_id', $space->id)->where('name', 'Boissons')->count());
    }
}
