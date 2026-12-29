<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuSpace;
use App\Models\Restaurant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MenuSpaceTest extends TestCase
{
    use RefreshDatabase;

    private function space(Restaurant $restaurant, string $name): MenuSpace
    {
        return MenuSpace::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'type' => 'bar',
        ]);
    }

    private function beers(MenuSpace $space): Category
    {
        return Category::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $space->restaurant_id,
            'menu_space_id' => $space->id,
            'name' => 'Bières',
        ]);
    }

    public function test_two_spaces_can_have_a_category_with_the_same_name(): void
    {
        $restaurant = Restaurant::factory()->create();

        $this->beers($this->space($restaurant, 'Bar'));
        $this->beers($this->space($restaurant, 'Terrasse'));

        $this->assertSame(2, Category::where('restaurant_id', $restaurant->id)->where('name', 'Bières')->count());
    }

    public function test_a_space_cannot_have_the_same_category_twice(): void
    {
        $space = $this->space(Restaurant::factory()->create(), 'Bar');
        $this->beers($space);

        $this->expectException(QueryException::class);

        $this->beers($space);
    }
}
