<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_requests', function (Blueprint $table) {
            $table->ulid('request_group_id')->nullable()->after('id')->index();
            $table->decimal('origin_lat', 10, 7)->nullable();
            $table->decimal('origin_lng', 10, 7)->nullable();
            $table->string('origin_label', 255)->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('decline_reason_code', 32)->nullable();
            $table->string('decline_note', 200)->nullable();
            $table->boolean('counteroffer_allow_keep')->default(false);
            $table->json('suggested_stop')->nullable();
            $table->boolean('booked_instantly')->default(false);
            $table->index(['status', 'expires_at']);
        });

        Schema::table('commute_offers', function (Blueprint $table) {
            $table->boolean('auto_book_enabled')->default(false);
            $table->dateTime('auto_book_offered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commute_offers', function (Blueprint $table) {
            $table->dropColumn(['auto_book_enabled', 'auto_book_offered_at']);
        });

        Schema::table('seat_requests', function (Blueprint $table) {
            $table->dropIndex(['status', 'expires_at']);
            $table->dropIndex(['request_group_id']);
            $table->dropColumn([
                'request_group_id', 'origin_lat', 'origin_lng', 'origin_label', 'seen_at', 'ended_at',
                'decline_reason_code', 'decline_note', 'counteroffer_allow_keep', 'suggested_stop', 'booked_instantly',
            ]);
        });
    }
};
