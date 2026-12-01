<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_wait_timers', function (Blueprint $table): void {
            $table->string('arrival_source', 8)->nullable()->after('arrival_distance_meters');
        });
    }

    public function down(): void
    {
        Schema::table('trip_wait_timers', function (Blueprint $table): void {
            $table->dropColumn('arrival_source');
        });
    }
};
