<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL/MariaDB donnent à la première colonne TIMESTAMP « NOT NULL » d'une table
        // ON UPDATE CURRENT_TIMESTAMP : chaque modification de la session (clôture...) écrasait
        // l'heure d'ouverture. Un DATETIME simple n'a pas ce comportement.
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dateTime('opened_at')->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->timestamp('opened_at')->change();
        });
    }
};
