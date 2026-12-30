<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const RESTAURANT_CATEGORIES = ['Entrées', 'Plats Principaux', 'Desserts'];

    private const BAR_CATEGORIES = [
        'Softs & boissons fraîches', 'Jus frais', 'Eaux', 'Bières',
        'Cocktails sans alcool', 'Cocktails classiques', 'Cocktails signature',
        'Apéritifs', 'Gins', 'Vodkas', 'Rhums', 'Tequilas', 'Whiskies',
        'Cognacs & digestifs', 'Liqueurs', 'Shooters', 'Champagnes', 'Boissons chaudes',
    ];

    public function up(): void
    {
        $restaurantIds = DB::table('categories')->whereNull('menu_space_id')
            ->distinct()->pluck('restaurant_id');

        foreach ($restaurantIds as $restaurantId) {
            DB::transaction(fn () => $this->moveRestaurant($restaurantId));
        }
    }

    // Pas de retour arrière : les plats déplacés ne peuvent pas être démêlés.
    public function down(): void {}

    private function moveRestaurant(string $restaurantId): void
    {
        $orphans = DB::table('categories')->where('restaurant_id', $restaurantId)
            ->whereNull('menu_space_id')->get();

        $space = $this->space($restaurantId, 'Restaurant', 'restaurant');

        foreach ($orphans as $category) {
            if ($category->slug === 'boissons') {
                if (DB::table('menu_items')->where('category_id', $category->id)->exists()) {
                    $bar = $this->space($restaurantId, 'Bar', 'bar');
                    $this->ensureCategories($restaurantId, $bar, self::BAR_CATEGORIES);
                    $this->moveDishes($category->id, $this->categoryId($bar, self::BAR_CATEGORIES[0]));
                }
                DB::table('categories')->where('id', $category->id)->delete();

                continue;
            }

            $name = $category->slug === 'grillades' ? 'Plats Principaux' : $category->name;
            $existingId = $this->categoryId($space, $name);

            if ($existingId) {
                $this->moveDishes($category->id, $existingId);
                DB::table('categories')->where('id', $category->id)->delete();

                continue;
            }

            DB::table('categories')->where('id', $category->id)->update([
                'menu_space_id' => $space,
                'name' => $name,
                'slug' => $category->slug === 'grillades' ? 'plats-principaux' : $category->slug,
                'updated_at' => now(),
            ]);
        }

        $this->ensureCategories($restaurantId, $space, self::RESTAURANT_CATEGORIES);
    }

    private function space(string $restaurantId, string $name, string $type): string
    {
        $id = DB::table('menu_spaces')->where('restaurant_id', $restaurantId)
            ->where('name', $name)->value('id');

        if ($id) {
            return $id;
        }

        $id = (string) Str::uuid();
        DB::table('menu_spaces')->insert([
            'id' => $id,
            'restaurant_id' => $restaurantId,
            'name' => $name,
            'type' => $type,
            'display_order' => $type === 'bar' ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function categoryId(string $spaceId, string $name): ?string
    {
        return DB::table('categories')->where('menu_space_id', $spaceId)->where('name', $name)->value('id');
    }

    private function ensureCategories(string $restaurantId, string $spaceId, array $names): void
    {
        foreach ($names as $index => $name) {
            if ($this->categoryId($spaceId, $name)) {
                continue;
            }

            DB::table('categories')->insert([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'menu_space_id' => $spaceId,
                'name' => $name,
                'slug' => Str::slug($name),
                'display_order' => $index + 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function moveDishes(string $from, string $to): void
    {
        DB::table('menu_items')->where('category_id', $from)->update(['category_id' => $to]);
    }
};
