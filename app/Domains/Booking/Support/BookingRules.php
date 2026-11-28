<?php

namespace App\Domains\Booking\Support;

use App\Domains\Admin\Models\PlatformSetting;

final class BookingRules
{
    public static function answerDeadlineHours(): int
    {
        return self::get('booking.answer_deadline_hours');
    }

    public static function answerDeadlineEveningHour(): int
    {
        return self::get('booking.answer_deadline_evening_hour');
    }

    public static function lateRequestWindowMinutes(): int
    {
        return self::get('booking.late_request_window_minutes');
    }

    public static function lateRequestCutoffMinutes(): int
    {
        return self::get('booking.late_request_cutoff_minutes');
    }

    public static function swapOfferWaitMinutes(): int
    {
        return self::get('booking.swap_offer_wait_minutes');
    }

    public static function swapOfferWidenHoursBefore(): int
    {
        return self::get('booking.swap_offer_widen_hours_before');
    }

    public static function autoBookMinRatingTenths(): int
    {
        return self::get('booking.auto_book_min_rating_tenths');
    }

    public static function autoBookOfferAfter(): int
    {
        return self::get('booking.auto_book_offer_after');
    }

    public static function answeredListDays(): int
    {
        return self::get('booking.answered_list_days');
    }

    public static function firstTripMinHours(): int
    {
        return self::get('commute.first_trip_min_hours');
    }

    public static function suggestMaxWalkMinutes(): int
    {
        return self::get('commute.suggest_max_walk_minutes');
    }

    private static function get(string $key): int
    {
        return (int) PlatformSetting::value($key, config("rafeeq.{$key}"));
    }
}
