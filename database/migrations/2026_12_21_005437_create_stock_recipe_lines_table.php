<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_recipe_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('restaurant_id');
            $table->uuid('menu_item_id');
            $table->uuid('stock_ingredient_id');
            $table->decimal('quantity', 12, 3);
            $table->timestamps();

            $table->foreign('restaurant_id')
                ->references('id')
                ->on('restaurants')
                ->onDelete('cascade');

            $table->foreign('stock_ingredient_id')
                ->references('id')
                ->on('stock_ingredients')
                ->onDelete('cascade');

            $table->unique(['menu_item_id', 'stock_ingredient_id']);
            $table->index('restaurant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_recipe_lines');
    }
};
