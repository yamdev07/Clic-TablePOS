<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NewRestaurantCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_restaurant_starts_without_any_category(): void
    {
        $restaurant = Restaurant::factory()->create();

        $this->assertSame(0, Category::where('restaurant_id', $restaurant->id)->count());
    }
}
