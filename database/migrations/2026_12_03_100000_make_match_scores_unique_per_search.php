<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('match_scores')->delete();

        Schema::table('match_scores', function (Blueprint $table) {
            $table->unique(['demand_signature', 'scheduled_trip_id'], 'match_scores_search_trip_unique');
        });
    }

    public function down(): void
    {
        Schema::table('match_scores', function (Blueprint $table) {
            $table->dropUnique('match_scores_search_trip_unique');
        });
    }
};
