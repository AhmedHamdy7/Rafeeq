<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_requests', fn (Blueprint $table) => $table->dropIndex(['commute_offer_id', 'status']));
        Schema::table('group_members', fn (Blueprint $table) => $table->dropIndex(['status']));
        Schema::table('otp_challenges', fn (Blueprint $table) => $table->dropIndex(['phone_e164']));
        Schema::table('trip_sessions', fn (Blueprint $table) => $table->dropIndex(['current_status']));
        Schema::table('user_verifications', fn (Blueprint $table) => $table->dropIndex(['status']));
        Schema::table('match_scores', fn (Blueprint $table) => $table->dropIndex(['demand_signature']));
        Schema::table('commute_demands', function (Blueprint $table): void {
            $table->foreign('paired_demand_id')->references('id')->on('commute_demands')->nullOnDelete();
        });
        Schema::table('demand_points', fn (Blueprint $table) => $table->foreign('place_id')->references('id')->on('places')->cascadeOnDelete());
        Schema::table('demand_trips', fn (Blueprint $table) => $table->foreign('dest_place_id')->references('id')->on('places')->nullOnDelete());
        Schema::table('place_search_misses', fn (Blueprint $table) => $table->foreign('user_id')->references('id')->on('users')->nullOnDelete());
        Schema::table('reliability_event_appeals', fn (Blueprint $table) => $table->foreign('resolved_by_admin_id')->references('id')->on('admin_users')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('reliability_event_appeals', fn (Blueprint $table) => $table->dropForeign(['resolved_by_admin_id']));
        Schema::table('place_search_misses', fn (Blueprint $table) => $table->dropForeign(['user_id']));
        Schema::table('demand_trips', fn (Blueprint $table) => $table->dropForeign(['dest_place_id']));
        Schema::table('demand_points', fn (Blueprint $table) => $table->dropForeign(['place_id']));
        Schema::table('commute_demands', function (Blueprint $table): void {
            $table->dropForeign(['paired_demand_id']);
        });

        Schema::table('match_scores', fn (Blueprint $table) => $table->index('demand_signature'));
        Schema::table('user_verifications', fn (Blueprint $table) => $table->index('status'));
        Schema::table('trip_sessions', fn (Blueprint $table) => $table->index('current_status'));
        Schema::table('otp_challenges', fn (Blueprint $table) => $table->index('phone_e164'));
        Schema::table('group_members', fn (Blueprint $table) => $table->index('status'));
        Schema::table('seat_requests', fn (Blueprint $table) => $table->index(['commute_offer_id', 'status']));
    }
};
