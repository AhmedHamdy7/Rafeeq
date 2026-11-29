<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class RunningLate
{
    public const string REASON = 'driver_running_late';

    public static function freesTheRider(Booking $booking): bool
    {
        if ($booking->status !== BookingStatus::Confirmed) {
            return false;
        }

        $trip = $booking->relationLoaded('scheduledTrip') && $booking->scheduledTrip !== null
            ? $booking->scheduledTrip
            : ScheduledTrip::query()->whereKey($booking->scheduled_trip_id)->first();

        if ($trip === null || (int) $trip->running_late_minutes === 0) {
            return false;
        }

        if (LoadedStops::attendanceDecided($booking)) {
            return false;
        }

        $loaded = LoadedStops::of($trip);

        if ($loaded !== null) {
            return ! $loaded->contains(fn (NavigationStop $stop): bool => $stop->booking_id === $booking->getKey()
                && $stop->kind === NavigationStopKind::PassengerPickup
                && $stop->reached_at !== null);
        }

        return ! NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('booking_id', $booking->getKey())
            ->where('kind', NavigationStopKind::PassengerPickup->value)
            ->whereNotNull('reached_at')
            ->exists();
    }

    public static function stillAllowed(ScheduledTrip $trip, Collection $stops): bool
    {
        if (! in_array($trip->status, [ScheduledTripStatus::Scheduled, ScheduledTripStatus::Preparing, ScheduledTripStatus::EnRoute, ScheduledTripStatus::InProgress], true)) {
            return false;
        }

        $pickups = $stops->filter(fn (NavigationStop $stop): bool => $stop->kind === NavigationStopKind::PassengerPickup);

        return $pickups->isEmpty() || $pickups->contains(fn (NavigationStop $stop): bool => $stop->reached_at === null);
    }

    /**
     * @param  Collection<int, NavigationStop>  $stops
     * @param  Collection<string, Booking>  $bookings
     * @return array{riders: list<array<string, mixed>>, newArrivalAt: string|null, newArrivalLocal: string|null, lateByMinutes: int, countsAsLateDrive: bool}
     */
    public static function preview(ScheduledTrip $trip, Collection $stops, Collection $bookings, int $totalMinutes): array
    {
        $riders = [];

        foreach ($stops as $stop) {
            if ($stop->kind !== NavigationStopKind::PassengerPickup || $stop->reached_at !== null) {
                continue;
            }

            $booking = $bookings->get((string) $stop->booking_id);

            if ($booking === null) {
                continue;
            }

            $at = $stop->eta_at === null ? null : CarbonImmutable::instance($stop->eta_at)->addMinutes($totalMinutes);

            $riders[] = [
                'bookingId' => (string) $booking->getKey(),
                'firstName' => $booking->passenger?->public_first_name,
                'stopLabel' => $stop->label,
                'newPickupAt' => $at?->toIso8601String(),
                'newPickupLocal' => RideDayTimes::local($trip, $at),
            ];
        }

        $end = $stops->last(fn (NavigationStop $stop): bool => $stop->kind === NavigationStopKind::DriverEnd);
        $arrival = $end?->eta_at === null ? null : CarbonImmutable::instance($end->eta_at)->addMinutes($totalMinutes);

        return [
            'riders' => $riders,
            'newArrivalAt' => $arrival?->toIso8601String(),
            'newArrivalLocal' => RideDayTimes::local($trip, $arrival),
            'lateByMinutes' => $totalMinutes,
            'countsAsLateDrive' => true,
        ];
    }

    /**
     * @return array{minutes: int, newPickupLocal: string|null, newArrivalLocal: string|null}|null
     */
    public static function forBooking(Booking $booking, ScheduledTrip $trip): ?array
    {
        $minutes = (int) $trip->running_late_minutes;

        if ($minutes === 0 || $booking->status !== BookingStatus::Confirmed) {
            return null;
        }

        $stops = $trip->relationLoaded('navigationStops')
            ? $trip->navigationStops
            : NavigationStop::query()->where('scheduled_trip_id', $trip->getKey())->orderBy('sequence')->get();

        $pickup = $stops->first(fn (NavigationStop $stop): bool => $stop->booking_id === $booking->getKey() && $stop->kind === NavigationStopKind::PassengerPickup);
        $dropoff = $stops->first(fn (NavigationStop $stop): bool => $stop->booking_id === $booking->getKey() && $stop->kind === NavigationStopKind::PassengerDropoff);

        $newPickup = $pickup?->eta_at === null ? RideDayTimes::driverStart($trip) : CarbonImmutable::instance($pickup->eta_at)->addMinutes($minutes);
        $newArrival = $dropoff?->eta_at === null ? null : CarbonImmutable::instance($dropoff->eta_at)->addMinutes($minutes);

        return [
            'minutes' => $minutes,
            'newPickupLocal' => RideDayTimes::local($trip, $newPickup),
            'newArrivalLocal' => RideDayTimes::local($trip, $newArrival),
        ];
    }
}
