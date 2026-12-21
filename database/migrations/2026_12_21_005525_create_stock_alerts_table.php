<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('restaurant_id');
            $table->uuid('stock_ingredient_id');
            $table->string('status', 10);
            $table->decimal('remaining_quantity', 12, 3);
            $table->decimal('min_threshold', 12, 3);
            $table->boolean('is_read')->default(false);
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->foreign('restaurant_id')
                ->references('id')
                ->on('restaurants')
                ->onDelete('cascade');

            $table->foreign('stock_ingredient_id')
                ->references('id')
                ->on('stock_ingredients')
                ->onDelete('cascade');

            $table->index(['restaurant_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_alerts');
    }
};
