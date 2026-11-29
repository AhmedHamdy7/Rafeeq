<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Support\RideDayTimes;
use Carbon\CarbonImmutable;

final class KeepRiding
{
    private const int WEEK_DAYS = 7;

    /**
     * @return array{commuteId: string, daysMask: int, pickupLocal: string|null, days: list<array{weekday: int, date: string, state: string}>}|null
     */
    public static function for(Booking $booking): ?array
    {
        if ($booking->status !== BookingStatus::Completed && $booking->status !== BookingStatus::EndedEarly) {
            return null;
        }

        $request = $booking->seatRequest;

        if ($request === null || $request->commitment !== SeatRequestCommitment::OneRide) {
            return null;
        }

        $trip = $booking->scheduledTrip;
        $commuteId = (string) $trip?->commute_offer_id;

        if ($trip === null || $commuteId === '') {
            return null;
        }

        $alreadyWeekly = SeatRequest::query()
            ->where('passenger_user_id', $booking->passenger_user_id)
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('driver_profile_id', $booking->driver_profile_id)->select('id'))
            ->where('commitment', SeatRequestCommitment::EveryWeek->value)
            ->whereIn('status', [
                SeatRequestStatus::Pending->value,
                SeatRequestStatus::Approved->value,
                SeatRequestStatus::Waitlisted->value,
                SeatRequestStatus::Counteroffered->value,
            ])
            ->exists();

        if ($alreadyWeekly) {
            return null;
        }

        $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();

        $upcoming = ScheduledTrip::query()
            ->where('commute_offer_id', $commuteId)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->whereBetween('trip_date', [$today->toDateString(), $today->addDays(self::WEEK_DAYS)->toDateString()])
            ->orderBy('trip_date')
            ->get(['id', 'trip_date', 'seats_total', 'seats_taken']);

        $days = [];
        $mask = 0;

        foreach ($upcoming as $day) {
            $bit = DaysMask::bitForDate($day->trip_date);

            if (($mask & $bit) > 0) {
                continue;
            }

            $mask |= $bit;
            $days[] = [
                'weekday' => $bit,
                'date' => $day->trip_date->toDateString(),
                'state' => $day->hasSeatsAvailable() ? 'open' : 'full',
            ];
        }

        $pickup = $booking->agreed_pickup_at === null ? RideDayTimes::driverStart($trip) : CarbonImmutable::instance($booking->agreed_pickup_at);

        return [
            'commuteId' => $commuteId,
            'daysMask' => $mask,
            'pickupLocal' => $pickup?->setTimezone('Africa/Cairo')->format('H:i:s'),
            'days' => $days,
        ];
    }
}
