<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Matching\Actions\BuildDemandTripsAction;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Collection;

final class RoadDemand
{
    public const int ORIGIN_METERS = 5_000;

    public const int DESTINATION_METERS = 3_000;

    /**
     * @return Collection<int, DemandTrip>
     */
    public static function clustersOn(CommuteOffer $offer): Collection
    {
        $offer->loadMissing('locations');
        $origin = self::end($offer, CommuteLocationType::Origin);
        $destination = self::end($offer, CommuteLocationType::Destination);

        if ($origin === null || $destination === null) {
            return collect();
        }

        return DemandTrip::query()
            ->whereIn('origin_geohash', Geohash::cover($origin, self::ORIGIN_METERS, BuildDemandTripsAction::CELL))
            ->get()
            ->filter(fn (DemandTrip $trip): bool => Haversine::between($trip->destination(), $destination)->metres <= self::DESTINATION_METERS)
            ->values();
    }

    public static function count(CommuteOffer $offer): int
    {
        $mask = (int) ($offer->relationLoaded('schedule') ? $offer->schedule?->days_mask : $offer->schedule()->value('days_mask'));

        return (int) self::clustersOn($offer)
            ->filter(fn (DemandTrip $trip): bool => $mask === 0 || ($trip->days_mask & $mask) !== 0)
            ->sum('riders');
    }

    /**
     * @return array{commuteId: string, extraDays: list<array{weekday: string, riders: int}>, wayBack: array{riders: int, wantedLeaveLocal: string|null, yourLeaveLocal: string|null, seatsFree: int|null}|null, times: list<array{arriveByLocal: string, riders: int}>, demandCount: int}
     */
    public static function for(CommuteOffer $offer): array
    {
        $offer->loadMissing(['schedule', 'returnCommute.schedule']);
        $clusters = self::clustersOn($offer);
        $mask = (int) ($offer->schedule?->days_mask ?? 0);
        $extra = [];

        foreach (Weekday::cases() as $weekday) {
            if (DaysMask::fromBits($mask)->includes($weekday->bit())) {
                continue;
            }

            $riders = (int) $clusters->filter(fn (DemandTrip $trip): bool => ($trip->days_mask & $weekday->bit()) !== 0)->sum('riders');

            if ($riders > 0) {
                $extra[] = ['weekday' => $weekday->value, 'riders' => $riders];
            }
        }

        $times = [];

        foreach ($clusters->groupBy(fn (DemandTrip $trip): string => substr((string) $trip->arrive_by, 0, 5)) as $arrive => $group) {
            $times[] = ['arriveByLocal' => (string) $arrive, 'riders' => (int) $group->sum('riders')];
        }

        usort($times, fn (array $a, array $b): int => $b['riders'] <=> $a['riders']);
        $wayBackRiders = (int) $clusters->sum('way_back_riders');
        $return = $offer->returnCommute;
        $wanted = $clusters->filter(fn (DemandTrip $trip): bool => $trip->way_back_leave !== null)->sortByDesc('way_back_riders')->first()?->way_back_leave;

        return [
            'commuteId' => (string) $offer->id,
            'extraDays' => $extra,
            'wayBack' => $wayBackRiders === 0 ? null : [
                'riders' => $wayBackRiders,
                'wantedLeaveLocal' => $wanted === null ? null : substr((string) $wanted, 0, 5),
                'yourLeaveLocal' => $return?->schedule?->departure_time === null ? null : substr((string) $return->schedule->departure_time, 0, 5),
                'seatsFree' => $return === null ? null : (int) $return->seats_total,
            ],
            'times' => $times,
            'demandCount' => (int) $clusters
                ->filter(fn (DemandTrip $trip): bool => $mask === 0 || ($trip->days_mask & $mask) !== 0)
                ->sum('riders'),
        ];
    }

    private static function end(CommuteOffer $offer, CommuteLocationType $type): ?Coordinate
    {
        $location = $offer->locations->first(fn (CommuteLocation $location): bool => $location->type === $type);

        return $location === null ? null : new Coordinate((float) $location->lat, (float) $location->lng);
    }
}
