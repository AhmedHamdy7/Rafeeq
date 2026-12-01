<?php

namespace App\Domains\Trip\Support;

use App\Domains\Admin\Models\PlatformSetting;

final class RideDaySettings
{
    public static function eveningCheckHour(): int
    {
        return self::get('attendance.evening_check_hour');
    }

    public static function driverSummaryHour(): int
    {
        return self::get('attendance.driver_summary_hour');
    }

    public static function leaveNowBufferMinutes(): int
    {
        return max(0, self::get('trip.leave_now_buffer_minutes'));
    }

    public static function driverLeaveReminderMinutes(): int
    {
        return max(1, self::get('trip.driver_starting_soon_minutes'));
    }

    public static function waitExtendSeconds(): int
    {
        return max(1, self::get('trip.wait_extend_seconds'));
    }

    public static function runningLateMaxMinutes(): int
    {
        return max(1, self::get('trip.running_late_max_minutes'));
    }

    public static function dropoffGeofenceMeters(): int
    {
        return max(1, self::get('trip.dropoff_geofence_meters'));
    }

    public static function pickupGeofenceMeters(): int
    {
        return max(1, self::get('trip.pickup_geofence_meters'));
    }

    public static function dropoffDwellSeconds(): int
    {
        return max(1, self::get('trip.dropoff_dwell_seconds'));
    }

    public static function safeStopMaxMeters(): int
    {
        return max(1, self::get('trip.safe_stop_max_meters'));
    }

    public static function liveActivityMinIntervalSeconds(): int
    {
        return max(1, self::get('trip.live_activity_min_interval_seconds'));
    }

    public static function liveActivityMinEtaChangeMinutes(): int
    {
        return max(1, self::get('trip.live_activity_min_eta_change_minutes'));
    }

    public static function openDropoffCloseHours(): int
    {
        return max(1, self::get('trip.open_dropoff_close_hours'));
    }

    public static function unpaidDisputeAnswerDays(): int
    {
        return max(1, self::get('fees.unpaid_dispute_answer_days'));
    }

    public static function unpaidRideSettleDays(): int
    {
        return max(1, self::get('debt.unpaid_ride_settle_days'));
    }

    private static function get(string $key): int
    {
        return (int) PlatformSetting::value($key, config("rafeeq.{$key}"));
    }
}
