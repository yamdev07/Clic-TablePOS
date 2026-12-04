<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL/MariaDB ajoutent ON UPDATE CURRENT_TIMESTAMP à la première colonne TIMESTAMP « NOT NULL »
        // d'une table : la date d'une facture ou d'un Rapport Z figé serait réécrite à chaque modification.
        // On garde le type et la valeur par défaut (les insertions n'ont rien à changer), sans la réécriture.
        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('issued_at')->useCurrent()->change();
        });

        Schema::table('z_reports', function (Blueprint $table) {
            $table->timestamp('closed_at')->useCurrent()->change();
        });
    }

    public function down(): void
    {
        // Pas de retour arrière : l'ancien comportement était un défaut, pas un choix.
    }
};
