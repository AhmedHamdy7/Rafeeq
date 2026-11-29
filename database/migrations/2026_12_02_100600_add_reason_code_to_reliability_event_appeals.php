<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reliability_event_appeals', function (Blueprint $table) {
            $table->string('reason_code', 20)->nullable()->after('round');
        });
    }

    public function down(): void
    {
        Schema::table('reliability_event_appeals', function (Blueprint $table) {
            $table->dropColumn('reason_code');
        });
    }
};
