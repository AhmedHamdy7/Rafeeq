<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\ValueObjects\TripPosition;

/**
 * The car reached a rider's pickup by GPS (like D-25's drop-off geofence): the first reported point
 * within the radius of a pickup nobody has arrived at yet on this run.
 */
final class PickupGeofence
{
    /**
     * @param  array<int, TripPosition>  $positions
     * @return list<array{bookingId: string, at: TripPosition}>
     */
    public static function reached(TripSession $session, array $positions): array
    {
        $pickups = Booking::query()
            ->where('scheduled_trip_id', $session->scheduled_trip_id)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereNotNull('pickup_lat')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('trip_wait_timers')
                ->where('trip_wait_timers.trip_session_id', $session->getKey())
                ->whereColumn('trip_wait_timers.booking_id', 'bookings.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('attendance')
                ->whereColumn('attendance.booking_id', 'bookings.id')
                ->whereNotNull('attendance.checked_in_at'))
            ->get(['id', 'pickup_lat', 'pickup_lng']);

        if ($pickups->isEmpty()) {
            return [];
        }

        $radius = min(RideDaySettings::pickupGeofenceMeters(), TripSettings::arrivalRadiusMeters());
        $reached = [];

        foreach ($pickups as $pickup) {
            $point = new Coordinate((float) $pickup->pickup_lat, (float) $pickup->pickup_lng);

            foreach ($positions as $position) {
                if (Haversine::between(new Coordinate($position->lat, $position->lng), $point)->metres <= $radius) {
                    $reached[] = ['bookingId' => (string) $pickup->id, 'at' => $position];

                    break;
                }
            }
        }

        return $reached;
    }
}
