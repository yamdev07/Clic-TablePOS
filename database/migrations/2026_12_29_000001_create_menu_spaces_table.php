<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_spaces', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('restaurant_id');
            $table->string('name', 100);
            $table->string('type', 20); // restaurant, bar ou other
            $table->integer('display_order')->default(0);
            $table->timestamps();

            $table->foreign('restaurant_id')->references('id')->on('restaurants')->onDelete('cascade');
            $table->unique(['restaurant_id', 'name']);
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->uuid('menu_space_id')->nullable()->after('restaurant_id');
            $table->foreign('menu_space_id')->references('id')->on('menu_spaces')->onDelete('cascade');
            $table->unique(['restaurant_id', 'menu_space_id', 'name']);
            $table->dropUnique(['restaurant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->unique(['restaurant_id', 'name']);
            $table->dropForeign(['menu_space_id']);
            $table->dropUnique(['restaurant_id', 'menu_space_id', 'name']);
            $table->dropColumn('menu_space_id');
        });

        Schema::dropIfExists('menu_spaces');
    }
};
