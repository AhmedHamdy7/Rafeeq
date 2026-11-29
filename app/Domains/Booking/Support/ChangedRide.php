<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\DisplacementReason;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Trip\Support\PickupTime;
use Carbon\CarbonImmutable;

final class ChangedRide
{
    public static function displacement(Booking $booking): ?DisplacementReason
    {
        if ($booking->status !== BookingStatus::CancelledByDriver) {
            return null;
        }

        return DisplacementReason::tryFrom((string) $booking->cancelled_reason)
            ?? match ($booking->cancel_code) {
                CancelCode::CommuteDeleted => DisplacementReason::CommuteDeleted,
                CancelCode::CommutePaused => DisplacementReason::CommutePaused,
                default => null,
            };
    }

    public static function pausedFrom(Booking $booking, ?CommuteOffer $offer): ?string
    {
        $trip = $booking->scheduledTrip;

        if ($booking->status !== BookingStatus::Confirmed || $offer === null || $trip === null
            || $offer->intake !== CommuteIntake::PausedForPause
            || $offer->operation !== CommuteOperation::Running
            || $offer->paused_from === null) {
            return null;
        }

        return $offer->paused_from->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    public static function for(Booking $booking): array
    {
        $trip = $booking->scheduledTrip;
        $offer = $trip?->commuteOffer;
        $pausedFrom = self::pausedFrom($booking, $offer);
        $displacement = self::displacement($booking);

        return [
            'displacementReason' => $displacement?->value,
            'pausedFrom' => $pausedFrom,
            'lastRideBeforePause' => $pausedFrom === null ? null : self::lastRideBefore($booking, (string) $offer->getKey(), $pausedFrom),
            'stillYours' => $booking->status === BookingStatus::RemovedBySwap ? self::stillYours($booking, (string) $trip?->commute_offer_id) : null,
            'alternatives' => self::alternatives($booking, $pausedFrom, $displacement),
        ];
    }

    /**
     * @return array{date: string, pickupLocal: string|null}|null
     */
    private static function lastRideBefore(Booking $booking, string $commuteId, string $pausedFrom): ?array
    {
        $last = Booking::query()
            ->where('bookings.passenger_user_id', $booking->passenger_user_id)
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->whereIn('bookings.scheduled_trip_id', ScheduledTrip::query()
                ->where('commute_offer_id', $commuteId)
                ->where('departure_at', '>', now())
                ->whereDate('trip_date', '<', $pausedFrom)
                ->select('id'))
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->orderByDesc('scheduled_trips.departure_at')
            ->select('bookings.*')
            ->with('scheduledTrip')
            ->first();

        if ($last === null) {
            return null;
        }

        $pickup = PickupTime::for($last) ?? CarbonImmutable::instance($last->scheduledTrip->departure_at);

        return [
            'date' => $last->scheduledTrip->trip_date->toDateString(),
            'pickupLocal' => $pickup->setTimezone('Africa/Cairo')->format('H:i'),
        ];
    }

    /**
     * @return array{daysMask: int, pickupLocal: string|null, pricePiastres: int}|null
     */
    private static function stillYours(Booking $booking, string $commuteId): ?array
    {
        $left = Booking::query()
            ->where('passenger_user_id', $booking->passenger_user_id)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->where('commute_offer_id', $commuteId)
                ->where('departure_at', '>', now())
                ->select('id'))
            ->with('scheduledTrip')
            ->get();

        if ($left->isEmpty()) {
            return null;
        }

        $first = $left->sortBy(fn (Booking $one) => $one->scheduledTrip->departure_at)->first();
        $pickup = PickupTime::for($first) ?? CarbonImmutable::instance($first->scheduledTrip->departure_at);

        return [
            'daysMask' => Weekday::mask($left->map(fn (Booking $one): Weekday => Weekday::of($one->scheduledTrip->trip_date))->unique()),
            'pickupLocal' => $pickup->setTimezone('Africa/Cairo')->format('H:i'),
            'pricePiastres' => intdiv((int) $first->price_snapshot_piastres, max(1, (int) $first->seats_reserved)),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function alternatives(Booking $booking, ?string $pausedFrom, ?DisplacementReason $displacement): ?array
    {
        $swapped = $booking->status === BookingStatus::RemovedBySwap;

        if ($pausedFrom === null && $displacement === null && ! $swapped) {
            return null;
        }

        $request = $booking->seat_request_id === null ? null : SeatRequest::query()->with('commuteOffer')->find($booking->seat_request_id);
        $trip = $booking->scheduledTrip;

        if ($pausedFrom !== null) {
            $trip = ScheduledTrip::query()
                ->where('commute_offer_id', $trip->commute_offer_id)
                ->whereDate('trip_date', '>=', $pausedFrom)
                ->orderBy('trip_date')
                ->first() ?? $trip;
        }

        $found = $request === null ? ['count' => 0, 'aroundLocal' => null, 'date' => $trip?->trip_date?->toDateString()] : RideAlternatives::for($request, $trip);

        if ($swapped) {
            return [
                'count' => (int) $found['count'],
                'weekday' => $trip === null ? null : Weekday::of($trip->trip_date)->value,
                'aroundLocal' => $found['aroundLocal'],
            ];
        }

        return [
            'count' => (int) $found['count'],
            'fromDate' => $pausedFrom ?? $found['date'] ?? $trip?->trip_date?->toDateString(),
        ];
    }
}
