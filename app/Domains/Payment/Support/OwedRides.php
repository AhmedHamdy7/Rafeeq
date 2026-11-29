<?php

namespace App\Domains\Payment\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Trip\Support\TripPlan;

final class OwedRides
{
    public static function refreshIfOwing(string $passengerUserId, string $driverUserId): void
    {
        $owing = UnpaidRide::query()
            ->where('passenger_user_id', $passengerUserId)
            ->where('driver_user_id', $driverUserId)
            ->where('status', UnpaidRideStatus::Open->value)
            ->exists();

        if ($owing) {
            self::refresh($passengerUserId, $driverUserId);
        }
    }

    public static function refresh(string $passengerUserId, string $driverUserId): void
    {
        $next = Booking::query()
            ->select('bookings.*')
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->where('bookings.passenger_user_id', $passengerUserId)
            ->where('bookings.driver_profile_id', $driverUserId)
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->where('scheduled_trips.status', ScheduledTripStatus::Scheduled->value)
            ->where('scheduled_trips.departure_at', '>', now())
            ->orderBy('scheduled_trips.departure_at')
            ->orderBy('bookings.id')
            ->with('scheduledTrip')
            ->first();

        $open = UnpaidRide::query()
            ->where('passenger_user_id', $passengerUserId)
            ->where('driver_user_id', $driverUserId)
            ->whereIn('status', [UnpaidRideStatus::Open->value, UnpaidRideStatus::OnHold->value])
            ->orderBy('created_at')
            ->get();

        $owed = 0;

        foreach ($open as $ride) {
            $attach = $ride->status === UnpaidRideStatus::Open
                && $next !== null
                && $next->scheduledTrip?->departure_at !== null
                && ! $next->scheduledTrip->departure_at->greaterThan($ride->settle_by);

            $settleBookingId = $attach ? (string) $next->getKey() : null;

            if ($ride->settle_booking_id !== $settleBookingId) {
                $ride->forceFill(['settle_booking_id' => $settleBookingId])->save();
            }

            $owed += $attach ? (int) $ride->amount_piastres : 0;
        }

        $stale = Booking::query()
            ->where('passenger_user_id', $passengerUserId)
            ->where('driver_profile_id', $driverUserId)
            ->where('status', BookingStatus::Confirmed->value)
            ->where('owed_rides_piastres', '!=', 0)
            ->whereHas('scheduledTrip', fn ($query) => $query
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now()))
            ->when($next !== null, fn ($query) => $query->whereKeyNot($next->getKey()))
            ->get(['id', 'scheduled_trip_id']);

        foreach ($stale as $booking) {
            Booking::query()->whereKey($booking->getKey())->update(['owed_rides_piastres' => 0]);
            TripPlan::bump((string) $booking->scheduled_trip_id);
        }

        if ($next !== null && (int) $next->owed_rides_piastres !== $owed) {
            $next->forceFill(['owed_rides_piastres' => $owed])->save();
            TripPlan::bump((string) $next->scheduled_trip_id);
        }
    }
}
