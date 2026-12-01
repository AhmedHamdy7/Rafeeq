<?php

namespace App\Domains\Reliability\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;

/**
 * What a late drive's line on his record says: how late, and at which pickup ("12 min late · By GPS
 * at Rehab Gate 2"). Kept on the event when it is written, because the trip moves on afterwards.
 */
final class LateDrive
{
    /**
     * @return array{minutesLate: int, stopLabel: string|null}
     */
    public static function details(ScheduledTrip $trip, int $minutesLate, ?string $stopLabel = null): array
    {
        $stopLabel ??= Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->orderBy('agreed_pickup_at')
            ->orderBy('id')
            ->value('pickup_label');

        return ['minutesLate' => max(0, $minutesLate), 'stopLabel' => $stopLabel];
    }
}
