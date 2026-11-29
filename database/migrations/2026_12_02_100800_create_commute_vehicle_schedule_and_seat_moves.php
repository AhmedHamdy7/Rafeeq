<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commute_vehicle_schedule', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('commute_offer_id')->constrained('commute_offers')->cascadeOnDelete();
            $table->string('weekday', 3);
            $table->foreignUlid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->date('from_date');
            $table->timestamps();

            $table->unique(['commute_offer_id', 'weekday', 'from_date'], 'cvs_offer_weekday_from_unique');
            $table->index('vehicle_id');
        });

        Schema::create('seat_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('seat_request_id')->constrained('seat_requests')->cascadeOnDelete();
            $table->foreignUlid('commute_offer_id')->constrained('commute_offers')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->foreignUlid('previous_vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('from_weekday', 3);
            $table->string('to_weekday', 3);
            $table->json('booking_ids');
            $table->string('status', 20);
            $table->dateTime('declined_at')->nullable();
            $table->timestamps();

            $table->index(['seat_request_id', 'status']);
            $table->index('commute_offer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seat_moves');
        Schema::dropIfExists('commute_vehicle_schedule');
    }
};
