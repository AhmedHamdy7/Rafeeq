<?php

namespace App\Domains\Driver\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Support\Collection;

final class SeatPlan
{
    /**
     * @return Collection<int, CommuteOffer>
     */
    public static function movingCommutes(DriverProfile $profile, Vehicle $vehicle): Collection
    {
        $outgoing = $profile->vehicles()->where('is_active', true)->whereKeyNot($vehicle->id)->pluck('id');

        if ($outgoing->isEmpty()) {
            return collect();
        }

        return CommuteOffer::query()
            ->where('driver_profile_id', $profile->user_id)
            ->whereIn('vehicle_id', $outgoing)
            ->whereNot('status', CommuteOfferStatus::Archived->value)
            ->orderBy('id')
            ->get();
    }

    public static function seatsOn(CommuteOffer $offer, Vehicle $vehicle): int
    {
        return (int) min((int) ($offer->seats_total ?? $vehicle->approved_seats), (int) $vehicle->approved_seats);
    }

    /**
     * @return array{vehicleId: string, seats: int, days: list<array{commuteId: string, weekday: string, over: int, dates: list<string>, riders: list<array{membershipId: string, bookingId: string, firstName: string|null, canMoveTo: list<string>}>}>, blocked: list<array{commuteId: string, weekday: string, riders: int}>}
     */
    public static function for(DriverProfile $profile, Vehicle $vehicle): array
    {
        $days = [];
        $blocked = [];

        foreach (self::movingCommutes($profile, $vehicle) as $offer) {
            foreach (self::overDays($offer, self::seatsOn($offer, $vehicle)) as $day) {
                $days[] = $day;
                $movable = count(array_filter($day['riders'], fn (array $rider): bool => $rider['canMoveTo'] !== []));

                if ($movable < $day['over']) {
                    $blocked[] = ['commuteId' => $day['commuteId'], 'weekday' => $day['weekday'], 'riders' => $day['over']];
                }
            }
        }

        return [
            'vehicleId' => (string) $vehicle->id,
            'seats' => (int) $vehicle->approved_seats,
            'days' => $days,
            'blocked' => $blocked,
        ];
    }

    /**
     * @return Collection<int, ScheduledTrip>
     */
    public static function futureTrips(CommuteOffer $offer): Collection
    {
        return ScheduledTrip::query()
            ->where('commute_offer_id', $offer->id)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->stillToDrive()
            ->orderBy('trip_date')
            ->get();
    }

    /**
     * @return list<array{commuteId: string, weekday: string, over: int, dates: list<string>, riders: list<array{membershipId: string, bookingId: string, firstName: string|null, canMoveTo: list<string>}>}>
     */
    private static function overDays(CommuteOffer $offer, int $seats): array
    {
        $trips = self::futureTrips($offer);
        $byWeekday = $trips->groupBy(fn (ScheduledTrip $trip): string => Weekday::of($trip->trip_date)->value);
        $peak = $byWeekday->map(fn (Collection $day): int => (int) $day->max('seats_taken'));
        $over = $peak->filter(fn (int $taken): bool => $taken > $seats);

        if ($over->isEmpty()) {
            return [];
        }

        $bookings = Booking::query()
            ->whereIn('scheduled_trip_id', $trips->filter(fn (ScheduledTrip $trip): bool => $over->has(Weekday::of($trip->trip_date)->value))->pluck('id')->all())
            ->where('status', BookingStatus::Confirmed->value)
            ->with(['seatRequest', 'passenger'])
            ->orderBy('id')
            ->get();

        $days = [];

        foreach ($over as $weekday => $taken) {
            $tripIds = $byWeekday[$weekday]->pluck('id')->all();
            $riders = [];

            foreach ($bookings->filter(fn (Booking $booking): bool => in_array($booking->scheduled_trip_id, $tripIds, true))->unique('seat_request_id') as $booking) {
                $weekly = $booking->seatRequest?->commitment === SeatRequestCommitment::EveryWeek;

                $riders[] = [
                    'membershipId' => (string) $booking->seat_request_id,
                    'bookingId' => (string) $booking->id,
                    'firstName' => $booking->passenger?->public_first_name,
                    'canMoveTo' => $weekly ? self::roomOn($peak, $seats, (string) $weekday, (int) $booking->seats_reserved) : [],
                ];
            }

            $days[] = [
                'commuteId' => (string) $offer->id,
                'weekday' => (string) $weekday,
                'over' => $taken - $seats,
                'dates' => $byWeekday[$weekday]->filter(fn (ScheduledTrip $trip): bool => (int) $trip->seats_taken > $seats)->map(fn (ScheduledTrip $trip): string => $trip->trip_date->toDateString())->values()->all(),
                'riders' => $riders,
            ];
        }

        return $days;
    }

    /**
     * @param  Collection<string, int>  $peak
     * @return list<string>
     */
    private static function roomOn(Collection $peak, int $seats, string $from, int $needed): array
    {
        return $peak
            ->filter(fn (int $taken, string $weekday): bool => $weekday !== $from && $taken + max(1, $needed) <= $seats)
            ->keys()
            ->map(fn ($weekday): string => (string) $weekday)
            ->values()
            ->all();
    }
}
