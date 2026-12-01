<?php

namespace App\Domains\Trip\Support;

use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Geo\Support\RouteRemainder;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Actions\RecordTripLocationAction;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Models\TripWaitTimer;
use App\Domains\Trip\ValueObjects\TripPosition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final readonly class LiveStopEtas
{
    private const int ROUTE_TTL_SECONDS = 3600;

    /**
     * @param  array<string, CarbonImmutable|null>  $etas
     * @param  array<string, CarbonImmutable>  $arrivals
     */
    private function __construct(
        public array $etas,
        public ?int $nextStopIndex,
        public ?string $nextStopId,
        public ?int $nextStopDistanceMeters,
        public ?string $carToNextStopPolyline,
        public bool $isLive,
        public ?CarbonImmutable $startedAt,
        public array $arrivals = [],
        public bool $fromGps = false,
    ) {}

    /**
     * @param  Collection<int, NavigationStop>  $stops
     */
    public static function for(ScheduledTrip $trip, Collection $stops): self
    {
        $session = $trip->tripSession;

        return self::at($trip, $stops, $session === null ? null : app(RecordTripLocationAction::class)->current($session));
    }

    /**
     * @param  Collection<int, NavigationStop>  $stops
     */
    public static function at(ScheduledTrip $trip, Collection $stops, ?TripPosition $position): self
    {
        $stops = $stops->sortBy('sequence')->values();
        $session = $trip->tripSession;
        $startedAt = $session?->started_at === null ? null : CarbonImmutable::instance($session->started_at);
        $underway = $session !== null && $session->current_status->isUnderway();

        $nextIndex = $stops->search(fn (NavigationStop $stop): bool => $stop->reached_at === null
            && $stop->kind !== NavigationStopKind::DriverStart);
        $nextIndex = $nextIndex === false ? null : $nextIndex;

        $planned = $stops->mapWithKeys(fn (NavigationStop $stop): array => [
            (string) $stop->getKey() => $stop->eta_at === null ? null : CarbonImmutable::instance($stop->eta_at),
        ])->all();

        $arrivals = $session === null ? [] : TripWaitTimer::query()
            ->where('trip_session_id', $session->getKey())
            ->whereNotNull('arrived_at')
            ->get(['booking_id', 'arrived_at'])
            ->mapWithKeys(fn (TripWaitTimer $timer): array => [
                (string) $timer->booking_id => CarbonImmutable::instance($timer->arrived_at),
            ])
            ->all();

        if (! $underway || $nextIndex === null) {
            return new self($planned, $nextIndex, $nextIndex === null ? null : (string) $stops[$nextIndex]->getKey(), null, null, false, $startedAt, $arrivals);
        }

        $next = $stops[$nextIndex];
        $now = CarbonImmutable::now();
        $distance = null;
        $polyline = null;

        if ($position !== null && $next->lat !== null) {
            $leg = self::leg($trip, $next, $position);
            $base = CarbonImmutable::instance($position->recordedAt)->addSeconds($leg['seconds']);
            $distance = $leg['metres'];
            $polyline = $leg['polyline'];
        } else {
            $reached = $stops->slice(0, $nextIndex)
                ->filter(fn (NavigationStop $stop): bool => $stop->reached_at !== null)
                ->last();
            $since = $reached?->reached_at !== null ? CarbonImmutable::instance($reached->reached_at) : $startedAt;
            $base = ($since ?? $now)->addSeconds((int) ($next->leg_duration_seconds ?? 0));
        }

        $clock = $base->lessThan($now) ? $now : $base;
        $live = ['etas' => [], 'distance' => $distance, 'polyline' => $polyline];

        foreach ($stops as $index => $stop) {
            if ($index < $nextIndex) {
                continue;
            }

            if ($index > $nextIndex) {
                $clock = $clock->addSeconds((int) ($stop->leg_duration_seconds ?? 0));
            }

            $live['etas'][(string) $stop->getKey()] = $clock->toIso8601String();
        }

        $etas = $planned;

        foreach ($live['etas'] as $stopId => $at) {
            $etas[$stopId] = CarbonImmutable::parse($at);
        }

        return new self(
            $etas,
            $nextIndex,
            (string) $next->getKey(),
            $live['distance'],
            $live['polyline'],
            true,
            $startedAt,
            $arrivals,
            $distance !== null,
        );
    }

    /**
     * @return array{seconds: int, metres: int, polyline: string}
     */
    private static function leg(ScheduledTrip $trip, NavigationStop $next, TripPosition $position): array
    {
        $key = sprintf('trip:%s:live-route:%s:%s', $trip->getKey(), $next->getKey(), $trip->itinerary_built_version);
        $car = new Coordinate($position->lat, $position->lng);
        $moment = $position->recordedAt->getTimestamp();

        $stored = Cache::get($key);
        $remainder = null;

        if (is_array($stored)) {
            $remainder = RouteRemainder::from(Polyline::decode($stored['polyline']), $car);
            $off = $remainder->offMetres > TripSettings::liveRouteOffMeters();
            $offBefore = $stored['offAt'] !== null && $stored['offAt'] !== $moment;
            $stale = now()->getTimestamp() - $stored['fetchedAt'] >= TripSettings::liveRouteRefreshSeconds();

            if ($stale || ($off && $offBefore)) {
                $stored = null;
            } elseif ($off !== ($stored['offAt'] !== null)) {
                $stored['offAt'] = $off ? $moment : null;
                Cache::put($key, $stored, self::ROUTE_TTL_SECONDS);
            }
        }

        if (! is_array($stored)) {
            $route = app(GeoQueryEngine::class)->routeBetween($car, new Coordinate((float) $next->lat, (float) $next->lng));

            $stored = [
                'polyline' => $route->polyline,
                'seconds' => $route->durationSeconds,
                'fetchedAt' => now()->getTimestamp(),
                'offAt' => null,
            ];

            Cache::put($key, $stored, self::ROUTE_TTL_SECONDS);

            $remainder = RouteRemainder::from($route->points(), $car);
        }

        $share = $remainder->totalMetres > 0.0 ? $remainder->remainingMetres / $remainder->totalMetres : 0.0;

        return [
            'seconds' => (int) round($stored['seconds'] * $share),
            'metres' => (int) round($remainder->remainingMetres),
            'polyline' => Polyline::encode($remainder->points),
        ];
    }

    /**
     * @param  Collection<int, NavigationStop>  $stops
     */
    public static function stopsBefore(Collection $stops, NavigationStop $target): int
    {
        return $stops
            ->filter(fn (NavigationStop $stop): bool => $stop->sequence < $target->sequence
                && $stop->reached_at === null
                && $stop->kind !== NavigationStopKind::DriverStart)
            ->count();
    }

    public function etaFor(NavigationStop $stop): ?CarbonImmutable
    {
        return $this->etas[(string) $stop->getKey()] ?? null;
    }

    public function arrivedAtFor(NavigationStop $stop): ?CarbonImmutable
    {
        if ($stop->kind !== NavigationStopKind::PassengerPickup || $stop->booking_id === null) {
            return null;
        }

        return $this->arrivals[(string) $stop->booking_id] ?? null;
    }

    public function reachedAtFor(NavigationStop $stop): ?CarbonImmutable
    {
        if ($stop->reached_at !== null) {
            return CarbonImmutable::instance($stop->reached_at);
        }

        return $stop->kind === NavigationStopKind::DriverStart ? $this->startedAt : null;
    }
}
