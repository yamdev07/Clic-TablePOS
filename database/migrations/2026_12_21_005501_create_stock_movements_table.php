<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('restaurant_id');
            $table->uuid('stock_ingredient_id');
            $table->string('ingredient_name', 100);
            $table->string('unit', 20);
            $table->string('type', 20);
            $table->decimal('delta', 12, 3);
            $table->decimal('quantity_before', 12, 3);
            $table->decimal('quantity_after', 12, 3);
            $table->uuid('order_id')->nullable();
            $table->string('order_number', 40)->nullable();
            $table->string('adjustment_reason', 40)->nullable();
            $table->string('supplier', 100)->nullable();
            $table->string('note', 255)->nullable();
            $table->string('user_id', 36)->nullable();
            $table->string('performed_by', 100)->nullable();
            $table->string('performed_by_role', 20)->nullable();
            $table->date('movement_date');
            $table->timestamps();

            $table->foreign('restaurant_id')
                ->references('id')
                ->on('restaurants')
                ->onDelete('cascade');

            $table->foreign('stock_ingredient_id')
                ->references('id')
                ->on('stock_ingredients')
                ->onDelete('cascade');

            $table->index(['restaurant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
