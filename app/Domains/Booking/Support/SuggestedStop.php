<?php

namespace App\Domains\Booking\Support;

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;

final class SuggestedStop
{
    /**
     * @param  list<array{stopId: string, label: ?string, walkMinutes: int, addedMinutes: int, isHisStop: bool, isHerPickup: bool, beforeHerDropoff: bool}>  $candidates
     * @return array{stopId: string, label: ?string, walkMinutes: int, addedMinutes: int}|null
     */
    public static function choose(array $candidates, int $maxWalkMinutes): ?array
    {
        $usable = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['isHisStop']
            && ! $candidate['isHerPickup']
            && $candidate['beforeHerDropoff']
            && $candidate['walkMinutes'] <= $maxWalkMinutes));

        usort($usable, fn (array $a, array $b): int => [$a['addedMinutes'], $a['walkMinutes']] <=> [$b['addedMinutes'], $b['walkMinutes']]);

        $first = $usable[0] ?? null;

        return $first === null ? null : [
            'stopId' => $first['stopId'],
            'label' => $first['label'],
            'walkMinutes' => $first['walkMinutes'],
            'addedMinutes' => $first['addedMinutes'],
        ];
    }

    /**
     * @return array{stopId: string, label: ?string, walkMinutes: int, addedMinutes: int}|null
     */
    public static function for(GeoQueryEngine $geo, CommuteOffer $offer, Coordinate $pickup, Coordinate $dropoff): ?array
    {
        $route = $offer->route_polyline === null ? null : new Route(
            polyline: $offer->route_polyline,
            distance: Distance::fromMetres((int) $offer->route_distance_meters),
            durationSeconds: (int) $offer->route_duration_seconds,
        );
        $dropoffProgress = $route === null ? 1.0 : $geo->progressAlongRoute($route, $dropoff);
        $candidates = [];

        foreach ($offer->locations as $stop) {
            if (! in_array($stop->type, [CommuteLocationType::Origin, CommuteLocationType::Pickup], true)) {
                continue;
            }

            $point = new Coordinate((float) $stop->lat, (float) $stop->lng);
            $isHers = Haversine::between($pickup, $point)->metres <= RequestFit::AT_STOP_METRES;

            $candidates[] = [
                'stopId' => (string) $stop->id,
                'label' => $stop->address,
                'walkMinutes' => $isHers ? 0 : self::walkMinutes($geo, $pickup, $point, $stop),
                'addedMinutes' => 0,
                'isHisStop' => true,
                'isHerPickup' => $isHers,
                'beforeHerDropoff' => $route === null || $geo->progressAlongRoute($route, $point) < $dropoffProgress,
            ];
        }

        return self::choose($candidates, BookingRules::suggestMaxWalkMinutes());
    }

    private static function walkMinutes(GeoQueryEngine $geo, Coordinate $from, Coordinate $to, CommuteLocation $stop): int
    {
        return (int) ceil($geo->walkingRoute($from, $to, (string) $stop->id)->durationSeconds / 60);
    }
}
