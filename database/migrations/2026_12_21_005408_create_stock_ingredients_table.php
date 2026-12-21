<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_ingredients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('restaurant_id');
            $table->string('name', 100);
            $table->string('category', 60)->nullable();
            $table->string('unit', 20);
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('min_threshold', 12, 3)->default(0);
            $table->string('preferred_supplier', 100)->nullable();
            $table->dateTime('last_restocked_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('restaurant_id')
                ->references('id')
                ->on('restaurants')
                ->onDelete('cascade');

            $table->index(['restaurant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_ingredients');
    }
};
