<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commute_swaps', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('commute_offer_id')->constrained('commute_offers')->cascadeOnDelete();
            $table->foreignUlid('in_seat_request_id')->constrained('seat_requests')->cascadeOnDelete();
            $table->foreignUlid('out_membership_id')->constrained('group_members')->cascadeOnDelete();
            $table->foreignUlid('out_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('scope', 20);
            $table->string('weekday', 3);
            $table->date('date');
            $table->text('reason');
            $table->string('status', 20);
            $table->dateTime('applies_at');
            $table->dateTime('applied_at')->nullable();
            $table->ulid('release_event_id')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'applies_at']);
            $table->index(['commute_offer_id', 'status']);
        });

        Schema::table('seat_offers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaces_booking_id');
        });
    }

    public function down(): void
    {
        Schema::table('seat_offers', function (Blueprint $table) {
            $table->foreignUlid('replaces_booking_id')->nullable()->after('seat_request_id')->constrained('bookings')->nullOnDelete();
        });

        Schema::dropIfExists('commute_swaps');
    }
};
