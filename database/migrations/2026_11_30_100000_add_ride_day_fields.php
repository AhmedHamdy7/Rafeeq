<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('attendance_answer', 16)->nullable()->after('status');
            $table->dateTime('attendance_answered_at')->nullable()->after('attendance_answer');
            $table->dateTime('evening_check_sent_at')->nullable()->after('attendance_answered_at');
            $table->dateTime('leave_now_sent_at')->nullable()->after('evening_check_sent_at');
            $table->string('cash_status', 16)->default('unknown')->after('payment_status');
            $table->unsignedBigInteger('owed_rides_piastres')->default(0)->after('fee_line_piastres');
        });

        Schema::table('scheduled_trips', function (Blueprint $table) {
            $table->unsignedSmallInteger('running_late_minutes')->default(0);
            $table->dateTime('running_late_at')->nullable();
            $table->unsignedInteger('plan_version')->default(0);
            $table->dateTime('leave_reminder_sent_at')->nullable();
            $table->dateTime('drive_tomorrow_sent_at')->nullable();
        });

        Schema::table('trip_wait_timers', function (Blueprint $table) {
            $table->dateTime('extended_at')->nullable();
        });

        Schema::table('attendance', function (Blueprint $table) {
            $table->string('dispute_passenger_note', 255)->nullable()->after('dispute_reason');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('quick_reply_key', 64)->nullable()->after('body');
        });

        Schema::create('live_activities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->nullable()->constrained('bookings')->cascadeOnDelete();
            $table->foreignUlid('scheduled_trip_id')->nullable()->constrained('scheduled_trips')->cascadeOnDelete();
            $table->string('platform', 16);
            $table->string('push_token', 512);
            $table->string('last_phase', 32)->nullable();
            $table->integer('last_eta_minutes')->nullable();
            $table->dateTime('last_sent_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->datetimes();
            $table->index(['booking_id', 'ended_at']);
            $table->index(['scheduled_trip_id', 'ended_at']);
            $table->index('updated_at');
        });

        Schema::create('safe_stops', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('place_id')->nullable()->constrained('places')->nullOnDelete();
            $table->string('label', 120);
            $table->string('label_ar', 120)->nullable();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->geography('point', subtype: 'point', srid: 4326);
            $table->boolean('active')->default(true);
            $table->datetimes();
            $table->spatialIndex('point');
            $table->index(['active', 'lat', 'lng']);
        });

        Schema::create('unpaid_rides', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('booking_id')->unique()->constrained('bookings')->cascadeOnDelete();
            $table->foreignUlid('passenger_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('driver_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('amount_piastres');
            $table->string('status', 16);
            $table->foreignUlid('settle_booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->dateTime('settle_by');
            $table->dateTime('disputed_at')->nullable();
            $table->string('dispute_note', 255)->nullable();
            $table->dateTime('answer_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->foreignUlid('decided_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('decision', 16)->nullable();
            $table->dateTime('settled_at')->nullable();
            $table->foreignUlid('debt_entry_id')->nullable()->constrained('debt_entries')->nullOnDelete();
            $table->datetimes();
            $table->index(['passenger_user_id', 'driver_user_id', 'status']);
            $table->index(['status', 'settle_by']);
            $table->index('settle_booking_id');
        });

        Schema::dropIfExists('group_attendance');
    }

    public function down(): void
    {
        Schema::create('group_attendance', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('commute_group_id')->constrained('commute_groups')->cascadeOnDelete();
            $table->foreignUlid('scheduled_trip_id')->constrained('scheduled_trips')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20);
            $table->dateTime('marked_at')->nullable();
            $table->datetimes();
            $table->unique(['commute_group_id', 'scheduled_trip_id', 'user_id'], 'group_attendance_unique_declaration');
        });

        Schema::dropIfExists('unpaid_rides');
        Schema::dropIfExists('safe_stops');
        Schema::dropIfExists('live_activities');

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('quick_reply_key');
        });

        Schema::table('attendance', function (Blueprint $table) {
            $table->dropColumn('dispute_passenger_note');
        });

        Schema::table('trip_wait_timers', function (Blueprint $table) {
            $table->dropColumn('extended_at');
        });

        Schema::table('scheduled_trips', function (Blueprint $table) {
            $table->dropColumn(['running_late_minutes', 'running_late_at', 'plan_version', 'leave_reminder_sent_at', 'drive_tomorrow_sent_at']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['attendance_answer', 'attendance_answered_at', 'evening_check_sent_at', 'leave_now_sent_at', 'cash_status', 'owed_rides_piastres']);
        });

    }
};
