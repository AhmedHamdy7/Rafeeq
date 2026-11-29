<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\NavigationStop;
use Illuminate\Support\Collection;

final class LoadedStops
{
    /**
     * @return Collection<int, NavigationStop>|null
     */
    public static function of(?ScheduledTrip $trip): ?Collection
    {
        if ($trip === null || ! $trip->relationLoaded('navigationStops')) {
            return null;
        }

        return $trip->navigationStops->sortBy([['sequence', 'asc'], ['id', 'asc']])->values();
    }

    public static function attendanceDecided(Booking $booking): bool
    {
        if ($booking->relationLoaded('attendance')) {
            $status = $booking->attendance?->status;

            return $status !== null && $status !== AttendanceStatus::Pending;
        }

        return Attendance::query()->whereKey($booking->getKey())->whereNot('status', AttendanceStatus::Pending->value)->exists();
    }
}
