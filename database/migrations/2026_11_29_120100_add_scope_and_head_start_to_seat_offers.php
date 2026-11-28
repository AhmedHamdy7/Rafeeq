<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_offers', function (Blueprint $table) {
            $table->string('scope', 20)->default('one_date')->after('source');
            $table->string('weekday', 3)->nullable()->after('scope');
            $table->date('from_date')->nullable()->after('weekday');
            $table->dateTime('head_start_until')->nullable()->after('from_date');
            $table->dateTime('widened_at')->nullable()->after('head_start_until');

            $table->index(['status', 'widened_at', 'head_start_until'], 'seat_offers_head_starts');
        });
    }

    public function down(): void
    {
        Schema::table('seat_offers', function (Blueprint $table) {
            $table->dropIndex('seat_offers_head_starts');
            $table->dropColumn(['scope', 'weekday', 'from_date', 'head_start_until', 'widened_at']);
        });
    }
};
