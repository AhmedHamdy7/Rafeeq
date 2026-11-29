<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Support\TestAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class PlateDay
{
    public static function from(ScheduledTrip $trip): CarbonImmutable
    {
        $timezone = $trip->relationLoaded('commuteSchedule') && $trip->commuteSchedule !== null
            ? $trip->commuteSchedule->timezone
            : 'Africa/Cairo';

        return CarbonImmutable::parse($trip->trip_date->toDateString(), $timezone)->startOfDay()->utc();
    }

    public static function shows(BookingStatus $status, ?ScheduledTrip $trip, ?string $bookingId = null): bool
    {
        if ($status !== BookingStatus::Confirmed || $trip === null) {
            return false;
        }

        if ($bookingId !== null && self::forced($bookingId)) {
            return true;
        }

        return ! CarbonImmutable::now()->lessThan(self::from($trip));
    }

    public static function force(string $bookingId): void
    {
        Cache::put(self::key($bookingId), true, now()->addDay());
    }

    private static function forced(string $bookingId): bool
    {
        return TestAccounts::apiEnabled() && Cache::has(self::key($bookingId));
    }

    private static function key(string $bookingId): string
    {
        return "testing:booking:{$bookingId}:plate-day";
    }
}
