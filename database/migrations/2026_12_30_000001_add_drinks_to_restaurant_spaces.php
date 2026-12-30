<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $spaces = DB::table('menu_spaces')->whereIn('type', ['restaurant', 'other'])->get();

        foreach ($spaces as $space) {
            $categories = DB::table('categories')->where('menu_space_id', $space->id);

            if ((clone $categories)->where('name', 'Boissons')->exists()) {
                continue;
            }

            DB::table('categories')->insert([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $space->restaurant_id,
                'menu_space_id' => $space->id,
                'name' => 'Boissons',
                'slug' => 'boissons',
                'display_order' => (int) $categories->max('display_order') + 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void {}
};
