<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_registers', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->string('location', 150)->nullable()->after('code');
            $table->unique(['restaurant_id', 'code']);
        });

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->string('code', 30)->nullable()->after('cash_register_id');
            $table->text('opening_note')->nullable();
            $table->text('closing_note')->nullable();
            $table->index('code');
        });

        // Reprise des données existantes
        $registers = DB::table('cash_registers')->orderBy('created_at')->orderBy('id')->get()->groupBy('restaurant_id');
        foreach ($registers as $list) {
            $n = 0;
            foreach ($list as $register) {
                $n++;
                DB::table('cash_registers')->where('id', $register->id)
                    ->update(['code' => sprintf('CAISSE-%02d', $n)]);
            }
        }

        $sessions = DB::table('cash_sessions')
            ->join('cash_registers', 'cash_registers.id', '=', 'cash_sessions.cash_register_id')
            ->select('cash_sessions.id', 'cash_sessions.opened_at', 'cash_registers.restaurant_id')
            ->orderBy('cash_sessions.opened_at')
            ->orderBy('cash_sessions.id')
            ->get();

        $counters = [];
        foreach ($sessions as $session) {
            $day = Carbon::parse($session->opened_at, 'UTC')->setTimezone('Africa/Porto-Novo')->format('Ymd');
            $key = $session->restaurant_id.'|'.$day;
            $counters[$key] = ($counters[$key] ?? 0) + 1;

            DB::table('cash_sessions')->where('id', $session->id)
                ->update(['code' => sprintf('SC-%s-%03d', $day, $counters[$key])]);
        }
    }

    public function down(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropIndex(['code']);
            $table->dropColumn(['code', 'opening_note', 'closing_note']);
        });

        Schema::table('cash_registers', function (Blueprint $table) {
            $table->dropUnique(['restaurant_id', 'code']);
            $table->dropColumn(['code', 'location']);
        });
    }
};
