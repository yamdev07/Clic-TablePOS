<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['super_admin', 'sous_admin', 'admin', 'manager', 'waiter', 'kitchen', 'cashier'])->default('waiter')->change();
            $table->string('previous_role', 30)->nullable();
            $table->uuid('previous_restaurant_id')->nullable();
            $table->uuid('promoted_by')->nullable();
            $table->dateTime('promoted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['previous_role', 'previous_restaurant_id', 'promoted_by', 'promoted_at']));
    }
};
