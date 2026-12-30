<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Observers\RestaurantObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_restaurant_gets_the_five_default_categories(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);

        $categories = Category::where('restaurant_id', $restaurant->id)->orderBy('display_order')->get();

        $this->assertSame(
            ['entrees', 'plats-principaux', 'grillades', 'desserts', 'boissons'],
            $categories->pluck('slug')->all()
        );
        $this->assertSame(
            ['Entrées', 'Plats Principaux', 'Grillades', 'Desserts', 'Boissons'],
            $categories->pluck('name')->all()
        );
    }

    public function test_creating_the_default_categories_twice_does_not_duplicate_them(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);

        (new RestaurantObserver)->ensureDefaultCategories($restaurant);

        $this->assertSame(5, Category::where('restaurant_id', $restaurant->id)->count());
    }

    public function test_each_restaurant_gets_its_own_categories(): void
    {
        $first = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($first);
        $second = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($second);

        $this->assertSame(5, Category::where('restaurant_id', $first->id)->count());
        $this->assertSame(5, Category::where('restaurant_id', $second->id)->count());
        $this->assertSame(10, Category::whereIn('restaurant_id', [$first->id, $second->id])->count());
    }

    public function test_a_dish_in_plats_principaux_or_grillades_gets_the_required_spice_options(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);

        foreach (['plats-principaux', 'grillades'] as $slug) {
            $category = Category::where('restaurant_id', $restaurant->id)->where('slug', $slug)->firstOrFail();
            $dish = MenuItem::factory()->create([
                'restaurant_id' => $restaurant->id,
                'category_id' => $category->id,
            ]);

            $names = $dish->options()->where('type', 'required_single')->orderBy('display_order')->pluck('name')->all();

            $this->assertSame(['Pimenté', 'Non pimenté'], $names, $slug);
        }
    }

    public function test_a_dish_in_entrees_gets_no_option(): void
    {
        $restaurant = Restaurant::factory()->create();
        (new \App\Observers\RestaurantObserver)->ensureDefaultCategories($restaurant);
        $category = Category::where('restaurant_id', $restaurant->id)->where('slug', 'entrees')->firstOrFail();
        $dish = MenuItem::factory()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
        ]);

        $this->assertSame(0, $dish->options()->count());
    }
}
