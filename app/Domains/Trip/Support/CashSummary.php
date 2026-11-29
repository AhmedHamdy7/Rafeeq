<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CashStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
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

        return [
            'tripId' => (string) $trip->getKey(),
            'collectedPiastres' => $collected,
            'expectedPiastres' => $money['collectPiastres'],
            'keepPiastres' => $money['keepPiastres'],
            'feePiastres' => $money['feePiastres'],
            'next' => $plan['next'],
            'riders' => $bookings->map(fn (Booking $booking): array => [
                'bookingId' => (string) $booking->getKey(),
                'firstName' => $booking->passenger?->public_first_name,
                'expectedPiastres' => TripPlan::amountToPay($booking),
                'owedPiastres' => (int) $booking->owed_rides_piastres,
                'owedFromDate' => isset($owedFrom[$booking->getKey()]) ? CarbonImmutable::parse((string) $owedFrom[$booking->getKey()])->toDateString() : null,
                'cashStatus' => $booking->cash_status->value,
            ])->values()->all(),
        ];
    }
}
