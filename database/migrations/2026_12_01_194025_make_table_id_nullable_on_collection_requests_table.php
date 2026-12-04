<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Une commande à emporter n'a pas de table : sa demande d'encaissement non plus
        Schema::table('collection_requests', function (Blueprint $table) {
            $table->uuid('table_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('collection_requests', function (Blueprint $table) {
            $table->uuid('table_id')->nullable(false)->change();
        });
    }
};
