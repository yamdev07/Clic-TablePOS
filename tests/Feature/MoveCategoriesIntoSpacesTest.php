<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuSpace;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MoveCategoriesIntoSpacesTest extends TestCase
{
    use RefreshDatabase;

    private function migrateData(): void
    {
        (require database_path('migrations/2026_12_29_000002_move_categories_into_spaces.php'))->up();
    }

    private function dishIn(Restaurant $restaurant, string $slug): MenuItem
    {
        return MenuItem::factory()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => Category::where('restaurant_id', $restaurant->id)->where('slug', $slug)->value('id'),
        ]);
    }

    public function test_grills_and_drinks_are_moved_without_losing_a_dish(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);
        $grill = $this->dishIn($restaurant, 'grillades');
        $drink = $this->dishIn($restaurant, 'boissons');

        $this->migrateData();

        $this->assertSame('Plats Principaux', $grill->fresh()->category->name);
        $this->assertSame('Softs & boissons fraîches', $drink->fresh()->category->name);
        $this->assertSame(2, MenuItem::where('restaurant_id', $restaurant->id)->count());
        $this->assertSame(2, MenuSpace::where('restaurant_id', $restaurant->id)->count());
        $this->assertSame(21, Category::where('restaurant_id', $restaurant->id)->count());
    }

    public function test_without_drinks_no_bar_is_created(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);

        $this->migrateData();

        $this->assertSame(['Restaurant'], MenuSpace::where('restaurant_id', $restaurant->id)->pluck('name')->all());
        $this->assertSame(
            ['Entrées', 'Plats Principaux', 'Desserts'],
            Category::where('restaurant_id', $restaurant->id)->orderBy('display_order')->pluck('name')->all()
        );
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);
        $this->dishIn($restaurant, 'boissons');

        $this->migrateData();
        $before = Category::where('restaurant_id', $restaurant->id)->orderBy('id')->pluck('id')->all();
        $this->migrateData();

        $this->assertSame($before, Category::where('restaurant_id', $restaurant->id)->orderBy('id')->pluck('id')->all());
    }
}
