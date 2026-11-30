<?php

namespace App\Observers;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuItemOption;
use App\Models\Restaurant;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class RestaurantObserver
{
    private const DEFAULT_CATEGORIES = [
        ['name' => 'Entrées', 'slug' => 'entrees', 'display_order' => 1],
        ['name' => 'Plats Principaux', 'slug' => 'plats-principaux', 'display_order' => 2],
        ['name' => 'Grillades', 'slug' => 'grillades', 'display_order' => 3],
        ['name' => 'Desserts', 'slug' => 'desserts', 'display_order' => 4],
        ['name' => 'Boissons', 'slug' => 'boissons', 'display_order' => 5],
    ];

    private const SPICE_CATEGORIES = ['plats-principaux', 'grillades'];

    private const DEFAULT_SPICE_OPTIONS = [
        ['name' => 'Pimenté', 'display_order' => 0],
        ['name' => 'Non pimenté', 'display_order' => 1],
    ];

    private static ?bool $hasOptionTable = null;

    public function created(Restaurant $restaurant): void
    {
        $this->ensureDefaultCategories($restaurant);
        $this->ensureRequiredSpiceOptionsForRestaurant($restaurant);
    }

    public function ensureDefaultCategories(Restaurant $restaurant): void
    {
        foreach (self::DEFAULT_CATEGORIES as $catData) {
            Category::firstOrCreate(
                [
                    'restaurant_id' => $restaurant->id,
                    'slug' => $catData['slug'],
                ],
                [
                    'id' => (string) Str::uuid(),
                    'name' => $catData['name'],
                    'display_order' => $catData['display_order'],
                    'is_active' => true,
                ]
            );
        }
    }

    public function ensureRequiredSpiceOptionsForRestaurant(Restaurant $restaurant): void
    {
        if (! $this->optionTableExists()) {
            return;
        }

        $items = MenuItem::where('restaurant_id', $restaurant->id)
            ->whereHas('category', function ($q) {
                $q->whereIn('slug', self::SPICE_CATEGORIES);
            })
            ->with('options')
            ->get();

        foreach ($items as $item) {
            $this->ensureRequiredSpiceOptionsForItem($item);
        }
    }

    public function ensureRequiredSpiceOptionsForItem(MenuItem $item): void
    {
        if (! $this->optionTableExists()) {
            return;
        }

        $categorySlug = $item->category?->slug;
        if (! in_array($categorySlug, self::SPICE_CATEGORIES, true)) {
            return;
        }

        $hasRequired = $item->options()
            ->where('type', 'required_single')
            ->exists();

        if ($hasRequired) {
            return;
        }

        foreach (self::DEFAULT_SPICE_OPTIONS as $opt) {
            MenuItemOption::create([
                'id' => (string) Str::uuid(),
                'menu_item_id' => $item->id,
                'type' => 'required_single',
                'name' => $opt['name'],
                'price_delta' => 0,
                'linked_menu_item_id' => null,
                'display_order' => $opt['display_order'],
                'is_available' => true,
            ]);
        }
    }

    private function optionTableExists(): bool
    {
        if (self::$hasOptionTable !== null) {
            return self::$hasOptionTable;
        }

        $table = (new MenuItemOption)->getTable();
        return self::$hasOptionTable = Schema::hasTable($table);
    }
}
