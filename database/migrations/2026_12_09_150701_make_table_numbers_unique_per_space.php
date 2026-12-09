<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tables', function (Blueprint $table) {
            // Numéro « actif » : le numéro tant que la table existe, NULL une fois archivée
            $table->string('active_number')->nullable()->virtualAs('IF(deleted_at IS NULL, number, NULL)');
            $table->unique(['restaurant_id', 'space', 'active_number'], 'tables_space_active_number_unique');
        });

        Schema::table('tables', function (Blueprint $table) {
            $table->dropUnique('tables_restaurant_id_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tables', function (Blueprint $table) {
            $table->unique(['restaurant_id', 'number'], 'tables_restaurant_id_number_unique');
        });

        Schema::table('tables', function (Blueprint $table) {
            $table->dropUnique('tables_space_active_number_unique');
            $table->dropColumn('active_number');
        });
    }
};
