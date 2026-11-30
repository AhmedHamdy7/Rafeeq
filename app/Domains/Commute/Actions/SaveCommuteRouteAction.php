<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\AreaRegistry;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use Illuminate\Support\Facades\DB;

/**
 * The route of a commute: where it starts, where it ends, and where it is
 * willing to stop (Chapter 4 §3).
 *
 * Locations are replaced wholesale rather than patched. A route is one thing,
 * not a set of independent points — a partial update could leave an origin from
 * one journey with a destination from another, and the sequence numbers would
 * have to be reconciled anyway.
 *
 * Sequence follows the ERD: origin is 0, destination is 999, and pickups sit in
 * between in the order the driver listed them. Leaving a large gap means a
 * pickup can be inserted later without renumbering everything after it.
 */
final readonly class SaveCommuteRouteAction
{
    private const int DESTINATION_SEQUENCE = 999;

    public function __construct(
        private GeoQueryEngine $geo,
        private SaveCommuteScheduleAction $schedule,
        private AreaRegistry $areas,
    ) {}

    /**
     * @param  array<string, mixed>  $route  validated upstream: origin, destination,
     *                                       and optional pickups/dropoffs
     */
    public function execute(CommuteOffer $offer, array $route): CommuteOffer
    {
        CommuteState::assertEditable($offer);

        $origin = new Coordinate((float) $route['origin']['lat'], (float) $route['origin']['lng']);
        $destination = new Coordinate((float) $route['destination']['lat'], (float) $route['destination']['lng']);

        $this->assertDistinct($origin, $destination);

        $pickups = $route['pickups'] ?? [];
        $dropoffs = $route['dropoffs'] ?? [];

        $this->assertWithinLimits($pickups, $dropoffs);
        $this->assertStopsAreOnTheWay($origin, $destination, $pickups, $dropoffs);

        DB::transaction(function () use ($offer, $route, $pickups, $dropoffs): void {
            $offer->locations()->delete();

            $this->store($offer, CommuteLocationType::Origin, $route['origin'], 0);

            $sequence = 1;

            foreach ($pickups as $pickup) {
                $this->store($offer, CommuteLocationType::Pickup, $pickup, $sequence++);
            }

            foreach ($dropoffs as $dropoff) {
                $this->store($offer, CommuteLocationType::Dropoff, $dropoff, $sequence++);
            }

            $this->store($offer, CommuteLocationType::Destination, $route['destination'], self::DESTINATION_SEQUENCE);

            // Cleared, not recomputed: the stored route and bounding box belong
            // to the journey as published. Recomputing here would spend a
            // provider call on a draft the driver is still editing, and publish
            // computes it anyway.
            $offer->forceFill([
                'route_polyline' => null,
                'route_distance_meters' => null,
                'route_duration_seconds' => null,
                'route_fetched_at' => null,
                'bbox_min_lat' => null,
                'bbox_max_lat' => null,
                'bbox_min_lng' => null,
                'bbox_max_lng' => null,
            ])->save();

            $offer->touch();
        });

        $offer->load('locations');
        $this->schedule->refreshEstimates($offer);

        return $offer;
    }

    public function prefill(CommuteOffer $offer, ?UserPlace $origin, ?UserPlace $destination): void
    {
        if ($origin !== null && $destination !== null && self::sameSpot($this->geo, $origin->coordinate(), $destination->coordinate())) {
            return;
        }

        foreach ([[CommuteLocationType::Origin, $origin, 0], [CommuteLocationType::Destination, $destination, self::DESTINATION_SEQUENCE]] as [$type, $place, $sequence]) {
            if ($place !== null) {
                $this->store($offer, $type, [
                    'lat' => $place->lat,
                    'lng' => $place->lng,
                    'address' => $place->label ?? $place->name,
                    'placeId' => $place->place_id,
                ], $sequence);
            }
        }
    }

    /**
     * Chapter 4 §3: "origin cannot equal destination". Compared by distance
     * rather than by exact coordinates, because two pins a few metres apart are
     * the same place as far as a journey is concerned.
     */
    private function assertDistinct(Coordinate $origin, Coordinate $destination): void
    {
        if (self::sameSpot($this->geo, $origin, $destination)) {
            throw DomainException::of(ErrorCode::CommuteRouteInvalid, fields: [
                'route' => [__('commute.route.origin_equals_destination')],
            ]);
        }
    }

    public static function sameSpot(GeoQueryEngine $geo, Coordinate $origin, Coordinate $destination): bool
    {
        return $geo->distanceMeters($origin, $destination)->isWithin(Distance::fromMetres(200));
    }

    /**
     * @param  array<int, array<string, mixed>>  $pickups
     * @param  array<int, array<string, mixed>>  $dropoffs
     */
    private function assertWithinLimits(array $pickups, array $dropoffs): void
    {
        // Admin settings (COM-31: 3 + 3), not config: the partners move these without a deploy.
        if (count($pickups) > RouteSettings::maxPickupStops()
            || count($dropoffs) > RouteSettings::maxDropoffStops()) {
            throw DomainException::of(ErrorCode::CommuteRouteInvalid, fields: [
                'route' => [__('commute.route.too_many_stops')],
            ]);
        }
    }

    /**
     * Chapter 4 §3: "each pickup must be on the route within tolerance".
     *
     * The tolerance is the platform's whole-trip detour cap (COM-31,
     * `commute.max_trip_detour_minutes`). It used to be the driver's own
     * `max_detour_minutes`; the partners took that number away from drivers on
     * 2026-10-31 (C-1), because the time a detour costs is paid by the passengers
     * already in the car, not by the driver who chose it.
     *
     * @param  array<int, array<string, mixed>>  $pickups
     */
    public function assertStopsAreOnTheWay(
        Coordinate $origin,
        Coordinate $destination,
        array $pickups,
        array $dropoffs,
        ?Route $current = null,
    ): void {
        if ($pickups === [] && $dropoffs === []) {
            return;
        }

        $direct = $current ?? $this->geo->routeBetween($origin, $destination);
        $maxDetourMinutes = RouteSettings::maxTripDetourMinutes();
        $maxMetres = RouteSettings::farRadiusMeters();
        $fields = [];

        foreach (['pickups' => $pickups, 'dropoffs' => $dropoffs] as $list => $stops) {
            foreach ($stops as $index => $stop) {
                $point = new Coordinate((float) $stop['lat'], (float) $stop['lng']);

                if ($this->geo->distanceFromRoute($direct, $point)->metres > $maxMetres) {
                    $fields["{$list}.{$index}"] = [__($list === 'pickups' ? 'commute.route.pickup_too_far' : 'commute.route.dropoff_too_far', [
                        'km' => rtrim(rtrim(number_format($maxMetres / 1000, 1, '.', ''), '0'), '.'),
                    ])];

                    continue;
                }

                if ($this->geo->detourMinutes($direct, $point) > $maxDetourMinutes) {
                    $fields["{$list}.{$index}"] = [__($list === 'pickups' ? 'commute.route.pickup_off_route' : 'commute.route.dropoff_off_route', [
                        'minutes' => $maxDetourMinutes,
                    ])];
                }
            }
        }

        if ($fields !== []) {
            throw DomainException::of(ErrorCode::CommuteRouteInvalid, fields: $fields);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(CommuteOffer $offer, CommuteLocationType $type, array $input, int $sequence): void
    {
        $location = new CommuteLocation;
        $point = new Coordinate((float) $input['lat'], (float) $input['lng']);

        $location->fill([
            'commute_offer_id' => $offer->id,
            'place_id' => $input['placeId'] ?? null,
            'type' => $type->value,
            'point' => $point,
            'lat' => $input['lat'],
            'lng' => $input['lng'],
            'address' => $input['address'] ?? $input['label'] ?? null,
            'sequence' => $sequence,
            ...$this->areas->columns($input, $point),
        ]);

        $location->save();
    }
}
