<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CashStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Actions\ReportUnpaidRideAction;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Rating\Enums\RatingDirection;
use App\Domains\Rating\Models\Rating;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Models\TripSession;
use Carbon\CarbonImmutable;

final class CashSummary
{
    public const array RODE = [BookingStatus::Confirmed, BookingStatus::Completed, BookingStatus::EndedEarly];

    /**
     * @return array<string, mixed>
     */
    public static function for(ScheduledTrip $trip): array
    {
        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->whereIn('status', array_map(fn (BookingStatus $status): string => $status->value, self::RODE))
            ->with('passenger')
            ->orderBy('id')
            ->get();

        $owedFrom = UnpaidRide::query()
            ->whereIn('unpaid_rides.settle_booking_id', $bookings->modelKeys())
            ->whereIn('unpaid_rides.status', [UnpaidRideStatus::Open->value, UnpaidRideStatus::Collected->value])
            ->join('bookings', 'bookings.id', '=', 'unpaid_rides.booking_id')
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->groupBy('unpaid_rides.settle_booking_id')
            ->selectRaw('unpaid_rides.settle_booking_id as settle_booking_id, MIN(scheduled_trips.trip_date) as owed_from')
            ->pluck('owed_from', 'settle_booking_id');

        $money = TripPlan::money($bookings);
        $collected = (int) $bookings
            ->filter(fn (Booking $booking): bool => $booking->cash_status === CashStatus::Paid)
            ->sum(fn (Booking $booking): int => TripPlan::amountToPay($booking));

        $plan = TripPlan::for($trip);
        $stars = Rating::query()
            ->whereIn('booking_id', $bookings->modelKeys())
            ->where('direction', RatingDirection::DriverToPassenger->value)
            ->pluck('stars', 'booking_id');
        $reported = UnpaidRide::query()->whereIn('booking_id', $bookings->modelKeys())->pluck('booking_id')->flip();
        $reports = app(ReportUnpaidRideAction::class);
        $arrived = self::arrivedAt($trip);
        $promised = self::promiseOf($trip);

        return [
            'tripId' => (string) $trip->getKey(),
            'collectedPiastres' => $collected,
            'expectedPiastres' => $money['collectPiastres'],
            'keepPiastres' => $money['keepPiastres'],
            'feePiastres' => $money['feePiastres'],
            'next' => $plan['next'],
            'arrivedAtLocal' => RideDayTimes::local($trip, $arrived),
            'arrivalDeltaMinutes' => $arrived === null || $promised === null ? null : (int) round(CarbonImmutable::instance($promised)->diffInSeconds($arrived, absolute: false) / 60),
            'riders' => $bookings->map(fn (Booking $booking): array => [
                'bookingId' => (string) $booking->getKey(),
                'firstName' => $booking->passenger?->public_first_name,
                'expectedPiastres' => TripPlan::amountToPay($booking),
                'owedPiastres' => (int) $booking->owed_rides_piastres,
                'owedFromDate' => isset($owedFrom[$booking->getKey()]) ? CarbonImmutable::parse((string) $owedFrom[$booking->getKey()])->toDateString() : null,
                'cashStatus' => $booking->cash_status->value,
                'ratedStars' => isset($stars[$booking->getKey()]) ? (int) $stars[$booking->getKey()] : null,
                'unpaidReported' => isset($reported[$booking->getKey()]),
                'canReportUnpaid' => ! isset($reported[$booking->getKey()]) && $reports->canReport($booking),
            ])->values()->all(),
        ];
    }

    /**
     * This run's own arrival promise (or, on a way back, its estimate). Never one that is not of this
     * run's day: a promise more than half a day from the departure is stale, and no answer beats a
     * wrong one.
     */
    private static function promiseOf(ScheduledTrip $trip): ?CarbonImmutable
    {
        $at = $trip->promised_arrival_at ?? $trip->estimated_arrival_at;

        if ($at === null || $trip->departure_at === null) {
            return null;
        }

        $at = CarbonImmutable::instance($at);

        return abs(CarbonImmutable::instance($trip->departure_at)->diffInHours($at, absolute: false)) > 12 ? null : $at;
    }

    /**
     * When the run got to its end: the end stop reached, else when the driver completed it.
     */
    private static function arrivedAt(ScheduledTrip $trip): ?CarbonImmutable
    {
        $end = NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('kind', NavigationStopKind::DriverEnd->value)
            ->value('reached_at');
        $completed = $end ?? TripSession::query()->where('scheduled_trip_id', $trip->getKey())->value('completed_at');

        return $completed === null ? null : CarbonImmutable::parse($completed, 'UTC');
    }
}
