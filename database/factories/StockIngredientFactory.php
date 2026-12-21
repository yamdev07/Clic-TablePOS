<?php

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\StockIngredient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class StockIngredientFactory extends Factory
{
    protected $model = StockIngredient::class;

    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(),
            'restaurant_id' => Restaurant::factory(),
            'name' => 'Ingrédient '.fake()->unique()->numberBetween(1, 100000),
            'category' => 'Épicerie & Céréales',
            'unit' => 'kg',
            'quantity' => 10,
            'min_threshold' => 2,
        ];
    }
}
