<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('change_proposals')
            ->whereIn('status', ['rejected', 'expired', 'pending'])
            ->update(['status' => 'withdrawn', 'withdrawn_at' => DB::raw('COALESCE(withdrawn_at, updated_at)')]);

        DB::table('change_proposals')
            ->whereNull('effective_from')
            ->update(['effective_from' => DB::raw('DATE(expires_at)')]);

        Schema::dropIfExists('change_approvals');

        Schema::table('change_proposals', function (Blueprint $table) {
            $table->dropIndex(['status', 'expires_at']);
            $table->dropConstrainedForeignId('scheduled_trip_id');
            $table->dropColumn(['scope', 'version', 'expires_at']);
        });

        Schema::table('change_proposals', function (Blueprint $table) {
            $table->date('effective_from')->nullable(false)->change();
            $table->foreignUlid('linked_commute_offer_id')->nullable()->after('commute_offer_id')
                ->constrained('commute_offers')->nullOnDelete();
            $table->string('note', 500)->nullable()->after('previous');
            $table->index(['status', 'effective_from']);
        });

        Schema::create('change_proposal_riders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('change_proposal_id')->constrained('change_proposals')->cascadeOnDelete();
            $table->foreignUlid('passenger_user_id')->constrained('users')->cascadeOnDelete();
            $table->json('legs');
            $table->unsignedTinyInteger('weekdays_mask');
            $table->date('last_ride_date')->nullable();
            $table->dateTime('answer_by');
            $table->string('response', 10)->default('none');
            $table->dateTime('responded_at')->nullable();
            $table->unsignedSmallInteger('answer_count')->default(0);
            $table->dateTime('reminded_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['change_proposal_id', 'passenger_user_id'], 'change_proposal_riders_one_per_rider');
            $table->index('passenger_user_id');
            $table->index(['response', 'answer_by']);
            $table->index(['response', 'reminded_at', 'answer_by']);
        });

        DB::table('seat_requests')->where('status', 'terms_changed')->update(['status' => 'ended']);

        Schema::table('group_members', function (Blueprint $table) {
            $table->date('last_ride_date')->nullable()->after('notice_given_at');
            $table->string('leave_reason_code', 20)->nullable()->after('last_ride_date');
            $table->index(['status', 'last_ride_date']);
        });

        DB::table('group_members')
            ->where('status', 'notice_given')
            ->whereNull('last_ride_date')
            ->update(['last_ride_date' => DB::raw('DATE(DATE_ADD(notice_given_at, INTERVAL 7 DAY))')]);

        Schema::table('commute_groups', function (Blueprint $table) {
            $table->dropColumn('notice_period_days');
        });
    }

    public function down(): void
    {
        Schema::table('commute_groups', function (Blueprint $table) {
            $table->unsignedTinyInteger('notice_period_days')->default(7);
        });

        Schema::table('group_members', function (Blueprint $table) {
            $table->dropIndex(['status', 'last_ride_date']);
            $table->dropColumn(['last_ride_date', 'leave_reason_code']);
        });

        Schema::dropIfExists('change_proposal_riders');

        Schema::table('change_proposals', function (Blueprint $table) {
            $table->dropIndex(['status', 'effective_from']);
            $table->dropConstrainedForeignId('linked_commute_offer_id');
            $table->dropColumn('note');
            $table->date('effective_from')->nullable()->change();
        });

        Schema::table('change_proposals', function (Blueprint $table) {
            $table->foreignUlid('scheduled_trip_id')->nullable()->after('commute_offer_id')
                ->constrained('scheduled_trips')->cascadeOnDelete();
            $table->string('scope', 30)->default('all_future_on_this_weekday')->after('scheduled_trip_id');
            $table->unsignedInteger('version')->default(1)->after('status');
            $table->dateTime('expires_at')->nullable()->after('effective_from');
            $table->index(['status', 'expires_at']);
        });

        DB::table('change_proposals')->update(['expires_at' => DB::raw('effective_from')]);

        Schema::create('change_approvals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('change_proposal_id')->constrained('change_proposals')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('response', 20);
            $table->unsignedInteger('proposal_version');
            $table->dateTime('responded_at');
            $table->timestamps();

            $table->unique(
                ['change_proposal_id', 'booking_id', 'proposal_version'],
                'change_approvals_one_answer_per_version',
            );
        });
    }
};
