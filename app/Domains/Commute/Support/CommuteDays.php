<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Payment\Support\FeeSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class CommuteDays
{
    public const int UPCOMING_LIMIT = 14;

    /**
     * @return list<array{date: string, hoursAway: int, legs: list<array{leg: string, tripId: string, departureAtLocal: string|null, riders: int}>}>
     */
    public static function upcoming(TripPair $pair, int $limit = self::UPCOMING_LIMIT): array
    {
        $trips = ScheduledTrip::query()
            ->whereIn('commute_offer_id', $pair->ids())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->withCount(['bookings as riders_count' => fn ($query) => $query->where('status', BookingStatus::Confirmed->value)])
            ->orderBy('departure_at')
            ->orderBy('id')
            ->limit($limit * 2)
            ->get();

        $days = [];

        foreach ($trips->groupBy(fn (ScheduledTrip $trip): string => $trip->trip_date->toDateString()) as $date => $onDay) {
            if (count($days) >= $limit) {
                break;
            }

            $days[] = [
                'date' => (string) $date,
                'hoursAway' => self::hoursAway($onDay->first()->departure_at),
                'legs' => $onDay->map(fn (ScheduledTrip $trip): array => [
                    'leg' => $pair->leg((string) $trip->commute_offer_id),
                    'tripId' => (string) $trip->getKey(),
                    'departureAtLocal' => $trip->departure_local?->format('Y-m-d H:i:s'),
                    'riders' => (int) $trip->riders_count,
                ])->values()->all(),
            ];
        }

        return $days;
    }

    /**
     * @param  list<string>  $legs
     * @return Collection<int, ScheduledTrip>
     */
    public static function tripsOn(TripPair $pair, string $date, array $legs): Collection
    {
        $offerIds = collect($legs)
            ->map(fn (string $leg) => $pair->forLeg($leg)?->getKey())
            ->filter()
            ->map(fn ($id): string => (string) $id)
            ->all();

        if ($offerIds === []) {
            return new Collection;
        }

        return ScheduledTrip::query()
            ->whereIn('commute_offer_id', $offerIds)
            ->whereDate('trip_date', $date)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->with(['bookings' => fn ($query) => $query->where('status', BookingStatus::Confirmed->value)->with('passenger')->orderBy('id')])
            ->orderBy('departure_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @return array{legs: list<array{leg: string, tripId: string, departureAtLocal: string|null, riders: list<array{firstName: string}>}>, feePiastres: int, notice: string, feePercent: int, hoursAway: int|null}
     */
    public static function cancelPreview(TripPair $pair, Collection $trips): array
    {
        $fee = 0;
        $percent = 0;

        foreach ($trips as $trip) {
            $tripPercent = DriverFees::cancelPercent($trip->departure_at);
            $percent = max($percent, $tripPercent);
            $fee += (int) $trip->bookings->sum(fn (Booking $booking): int => DriverFees::amount($booking, $tripPercent));
        }

        $first = $trips->first();

        return [
            'legs' => $trips->map(fn (ScheduledTrip $trip): array => [
                'leg' => $pair->leg((string) $trip->commute_offer_id),
                'tripId' => (string) $trip->getKey(),
                'departureAtLocal' => $trip->departure_local?->format('Y-m-d H:i:s'),
                'riders' => $trip->bookings
                    ->map(fn (Booking $booking): array => ['firstName' => (string) ($booking->passenger?->public_first_name ?? '')])
                    ->values()
                    ->all(),
            ])->values()->all(),
            'feePiastres' => $fee,
            'notice' => $fee === 0 ? 'free' : self::notice($percent),
            'feePercent' => $fee === 0 ? 0 : (int) $percent,
            'hoursAway' => $first === null ? null : self::hoursAway($first->departure_at),
        ];
    }

    public static function notice(int $percent): string
    {
        return match (true) {
            $percent <= 0 => 'free',
            $percent >= FeeSettings::driverCancelShortPercent() => 'late',
            default => 'partial',
        };
    }

    public static function hoursAway(?CarbonImmutable $at): int
    {
        if ($at === null) {
            return 0;
        }

        return max(0, (int) floor(now()->diffInMinutes($at, absolute: false) / 60));
    }
}
