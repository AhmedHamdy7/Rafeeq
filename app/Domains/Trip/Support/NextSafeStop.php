<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Models\SafeStop;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use App\Domains\Trip\Actions\RecordTripLocationAction;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;

final readonly class NextSafeStop
{
    private const int ON_ROUTE_METERS = 200;

    private const float DEGREES_PER_METER = 1 / 111_000;

    private const int CITY_METERS_PER_MINUTE = 500;

    public function __construct(private GeoQueryEngine $geo) {}

    /**
     * @return array{label: string|null, lat: float, lng: float, etaMinutes: int}|null
     */
    public function for(Booking $booking, ScheduledTrip $trip): ?array
    {
        $trip->loadMissing(['tripSession', 'commuteOffer']);

        $car = $this->carPosition($trip);
        $route = $this->route($trip);

        if ($car !== null && $route !== null) {
            $safe = $this->safeStopAhead($route, $car);

            if ($safe !== null) {
                return $safe;
            }
        }

        return $this->nextTripStop($booking, $trip, $car);
    }

    public static function navigateUrl(?array $stop): ?string
    {
        if ($stop === null) {
            return null;
        }

        return rtrim((string) config('rafeeq.maps.directions_url'), '?').'?'.http_build_query([
            'api' => '1',
            'destination' => number_format($stop['lat'], 6, '.', '').','.number_format($stop['lng'], 6, '.', ''),
            'travelmode' => 'driving',
        ]);
    }

    private function carPosition(ScheduledTrip $trip): ?Coordinate
    {
        $session = $trip->tripSession;

        if ($session === null) {
            return null;
        }

        $position = app(RecordTripLocationAction::class)->current($session);

        return $position === null ? null : new Coordinate($position->lat, $position->lng);
    }

    private function route(ScheduledTrip $trip): ?Route
    {
        $polyline = $trip->itinerary_polyline ?? $trip->commuteOffer?->route_polyline;

        if ($polyline === null || ! Polyline::isReadable($polyline)) {
            return null;
        }

        return new Route(
            polyline: $polyline,
            distance: Distance::fromMetres((int) ($trip->itinerary_distance_meters ?? $trip->commuteOffer?->route_distance_meters ?? 0)),
            durationSeconds: (int) ($trip->itinerary_duration_seconds ?? $trip->commuteOffer?->route_duration_seconds ?? 0),
        );
    }

    /**
     * @return array{label: string|null, lat: float, lng: float, etaMinutes: int}|null
     */
    private function safeStopAhead(Route $route, Coordinate $car): ?array
    {
        $max = RideDaySettings::safeStopMaxMeters();
        $box = ($max + self::ON_ROUTE_METERS) * self::DEGREES_PER_METER;

        $candidates = SafeStop::query()
            ->where('active', true)
            ->whereBetween('lat', [$car->lat - $box, $car->lat + $box])
            ->whereBetween('lng', [$car->lng - $box, $car->lng + $box])
            ->get(['id', 'label', 'label_ar', 'lat', 'lng']);

        if ($candidates->isEmpty()) {
            return null;
        }

        $total = max(1, $route->distance->metres);
        $carAlong = $this->geo->progressAlongRoute($route, $car) * $total;
        $best = null;

        foreach ($candidates as $stop) {
            $point = new Coordinate((float) $stop->lat, (float) $stop->lng);

            if ($this->geo->distanceFromRoute($route, $point)->metres > self::ON_ROUTE_METERS) {
                continue;
            }

            $ahead = $this->geo->progressAlongRoute($route, $point) * $total - $carAlong;

            if ($ahead <= 0 || $ahead > $max || ($best !== null && $ahead >= $best['ahead'])) {
                continue;
            }

            $best = ['stop' => $stop, 'ahead' => $ahead];
        }

        if ($best === null) {
            return null;
        }

        $perMinute = $route->durationSeconds > 0 ? $total / ($route->durationSeconds / 60) : self::CITY_METERS_PER_MINUTE;
        $label = app()->getLocale() === 'ar' && $best['stop']->label_ar !== null ? $best['stop']->label_ar : $best['stop']->label;

        return [
            'label' => $label,
            'lat' => (float) $best['stop']->lat,
            'lng' => (float) $best['stop']->lng,
            'etaMinutes' => (int) max(1, ceil($best['ahead'] / max(1, $perMinute))),
        ];
    }

    /**
     * @return array{label: string|null, lat: float, lng: float, etaMinutes: int}|null
     */
    private function nextTripStop(Booking $booking, ScheduledTrip $trip, ?Coordinate $car): ?array
    {
        $next = NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->whereNull('reached_at')
            ->whereNot('kind', NavigationStopKind::DriverStart->value)
            ->where(fn ($query) => $query->whereNull('booking_id')->orWhere('booking_id', '!=', $booking->getKey())->orWhere('kind', NavigationStopKind::PassengerDropoff->value))
            ->orderBy('sequence')
            ->first();

        if ($next === null || $next->lat === null) {
            return null;
        }

        $point = new Coordinate((float) $next->lat, (float) $next->lng);
        $metres = $car === null ? 0 : $this->geo->distanceMeters($car, $point)->metres;

        return [
            'label' => $next->label,
            'lat' => (float) $next->lat,
            'lng' => (float) $next->lng,
            'etaMinutes' => (int) max(1, ceil($metres / self::CITY_METERS_PER_MINUTE)),
        ];
    }
}
