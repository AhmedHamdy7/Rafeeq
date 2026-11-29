<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paused_riders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('commute_offer_id')->constrained('commute_offers')->cascadeOnDelete();
            $table->foreignUlid('group_member_id')->nullable()->constrained('group_members')->nullOnDelete();
            $table->foreignUlid('seat_request_id')->nullable()->constrained('seat_requests')->nullOnDelete();
            $table->foreignUlid('passenger_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekdays_mask');
            $table->timestamp('paused_at');
            $table->timestamp('offered_at')->nullable();
            $table->timestamps();

            $table->unique(['commute_offer_id', 'passenger_user_id'], 'paused_riders_rider_unique');
            $table->index(['commute_offer_id', 'offered_at'], 'paused_riders_offer_index');
        });

        Schema::table('commute_offers', function (Blueprint $table): void {
            $table->unsignedInteger('pause_fee_piastres')->default(0)->after('paused_from');
            $table->index(['intake', 'operation', 'paused_from'], 'commute_offers_pause_due_index');
        });
    }

    public function down(): void
    {
        Schema::table('commute_offers', function (Blueprint $table): void {
            $table->dropIndex('commute_offers_pause_due_index');
            $table->dropColumn('pause_fee_piastres');
        });

        Schema::dropIfExists('paused_riders');
    }
};
