<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('actor_id')->nullable();
            $table->string('actor_name');
            $table->string('actor_role', 30);
            $table->string('action', 50);
            $table->string('target_type', 20);
            $table->uuid('target_id');
            $table->string('target_name');
            $table->text('details');
            $table->dateTime('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_logs');
    }
};
