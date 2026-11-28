<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_requests', function (Blueprint $table) {
            $table->string('fit_level', 8)->nullable();
            $table->index(['commute_offer_id', 'status', 'fit_level', 'expires_at'], 'seat_requests_inbox_best_index');
        });

        Schema::table('commute_offers', function (Blueprint $table) {
            $table->dateTime('auto_book_answered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commute_offers', function (Blueprint $table) {
            $table->dropColumn('auto_book_answered_at');
        });

        Schema::table('seat_requests', function (Blueprint $table) {
            $table->dropIndex('seat_requests_inbox_best_index');
            $table->dropColumn('fit_level');
        });
    }
};
