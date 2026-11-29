<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Support\DrawableRoad;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Matching\Models\DemandPoint;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;

final class RoadPickups
{
    public const int TIMED = 6;

    public const int ON_ROAD_MINUTES = 1;

    public const int DESTINATION_METERS = 3_000;

    public const int AVERAGE_METERS_PER_MINUTE = 500;

    public function __construct(private GeoQueryEngine $geo) {}

    /**
     * @return array{road: array{polyline: string, km: float, minutes: int}, suggested: list<array{id: string, label: string|null, lat: float, lng: float, riders: int, offRoadMinutes: int}>, moreRiders: int, candidates: list<array{id: string, label: string|null, lat: float, lng: float, riders: int, addedMinutes: int, tooFar: bool}>, maxPickups: int, pickupsLeft: int}|null
     */
    public function for(CommuteOffer $offer): ?array
    {
        $offer->loadMissing('locations');
        $origin = self::end($offer, CommuteLocationType::Origin);
        $destination = self::end($offer, CommuteLocationType::Destination);

        if ($origin === null || $destination === null) {
            return null;
        }

        $route = $this->geo->routeBetween($origin, $destination);
        $corridor = RouteSettings::demandCorridorMeters();
        $box = $route->boundingBox(Distance::fromMetres($corridor));

        $points = DemandPoint::query()
            ->whereBetween('lat', [$box->minLat, $box->maxLat])
            ->whereBetween('lng', [$box->minLng, $box->maxLng])
            ->get()
            ->filter(fn (DemandPoint $point): bool => Haversine::between($point->destination(), $destination)->metres <= self::DESTINATION_METERS
                && $this->geo->distanceFromRoute($route, $point->coordinate())->metres <= $corridor);

        $byPlace = [];

        foreach ($points as $point) {
            $byPlace[$point->place_id] ??= ['place_id' => (string) $point->place_id, 'lat' => $point->lat, 'lng' => $point->lng, 'riders' => 0];
            $byPlace[$point->place_id]['riders'] += $point->riders;
        }

        usort($byPlace, fn (array $a, array $b): int => $b['riders'] <=> $a['riders'] ?: strcmp($a['place_id'], $b['place_id']));

        $timed = array_slice($byPlace, 0, self::TIMED);
        $labels = Place::query()->whereKey(array_column($timed, 'place_id'))->get()->keyBy('id');
        $maxPickups = RouteSettings::maxPickupStops();
        $taken = $offer->locations->filter(fn (CommuteLocation $location): bool => $location->type === CommuteLocationType::Pickup)->count();
        $maxMinutes = RouteSettings::ownStopsMaxAddedMinutes();
        $maxMeters = RouteSettings::ownStopsMaxAddedMeters();
        $suggested = [];
        $candidates = [];

        foreach ($timed as $place) {
            $added = (int) ceil($this->geo->detourMinutes($route, new Coordinate($place['lat'], $place['lng'])));
            $label = $labels->get($place['place_id'])?->localName();

            if ($added <= self::ON_ROAD_MINUTES && count($suggested) < $maxPickups) {
                $suggested[] = ['id' => $place['place_id'], 'label' => $label, 'lat' => (float) $place['lat'], 'lng' => (float) $place['lng'], 'riders' => (int) $place['riders'], 'offRoadMinutes' => $added];

                continue;
            }

            $candidates[] = [
                'id' => $place['place_id'],
                'label' => $label,
                'lat' => (float) $place['lat'],
                'lng' => (float) $place['lng'],
                'riders' => (int) $place['riders'],
                'addedMinutes' => $added,
                'tooFar' => $added > $maxMinutes || $added * self::AVERAGE_METERS_PER_MINUTE > $maxMeters,
            ];
        }

        usort($candidates, fn (array $a, array $b): int => $b['riders'] <=> $a['riders'] ?: $a['addedMinutes'] <=> $b['addedMinutes']);

        return [
            'road' => self::road($route),
            'suggested' => $suggested,
            'moreRiders' => (int) array_sum(array_column(array_slice($byPlace, self::TIMED), 'riders')),
            'candidates' => $candidates,
            'maxPickups' => $maxPickups,
            'pickupsLeft' => (int) max(0, $maxPickups - $taken),
        ];
    }

    /**
     * @return array{polyline: string, km: float, minutes: int}
     */
    private static function road(Route $route): array
    {
        return [
            'polyline' => (string) DrawableRoad::of($route),
            'km' => round($route->distance->metres / 1000, 1),
            'minutes' => $route->durationMinutes(),
        ];
    }

    private static function end(CommuteOffer $offer, CommuteLocationType $type): ?Coordinate
    {
        $location = $offer->locations->first(fn (CommuteLocation $location): bool => $location->type === $type);

        return $location === null ? null : new Coordinate((float) $location->lat, (float) $location->lng);
    }
}
