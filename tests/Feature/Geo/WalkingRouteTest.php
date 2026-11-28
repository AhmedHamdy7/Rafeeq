<?php

use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Models\RouteCache;
use App\Domains\Geo\Support\CachingGeoEngine;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Geo\Support\GoogleRoutesGeoEngine;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Geo\Support\WalkEstimate;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->from = new Coordinate(30.0624, 31.3614);
    $this->stop = new Coordinate(30.0650, 31.3660);
});

function googleWalkEngine(): GeoQueryEngine
{
    return new CachingGeoEngine(new GoogleRoutesGeoEngine(
        apiKey: 'test-key',
        endpoint: 'https://routes.googleapis.com/directions/v2:computeRoutes',
        timeoutSeconds: 3,
    ));
}

it('asks Google Routes for a WALK route, without traffic', function () {
    Http::fake(['routes.googleapis.com/*' => Http::response(['routes' => [[
        'distanceMeters' => 620,
        'duration' => '480s',
        'polyline' => ['encodedPolyline' => 'abc'],
    ]]])]);

    $route = googleWalkEngine()->walkingRoute($this->from, $this->stop, 'stop-1');

    expect($route->distance->metres)->toBe(620)
        ->and($route->durationSeconds)->toBe(480)
        ->and($route->isFallback)->toBeFalse();

    Http::assertSent(function (Request $request): bool {
        return $request['travelMode'] === 'WALK' && ! isset($request['routingPreference']) && ! isset($request['departureTime']);
    });
});

it('caches a walk by the origin geohash (precision 8) and the stop id, for the setting in days', function () {
    Http::fake(['routes.googleapis.com/*' => Http::response(['routes' => [[
        'distanceMeters' => 620, 'duration' => '480s', 'polyline' => ['encodedPolyline' => 'abc'],
    ]]])]);

    $engine = googleWalkEngine();
    $engine->walkingRoute($this->from, $this->stop, 'stop-1');

    $nearby = new Coordinate(30.06241, 31.36141);
    expect(Geohash::encode($nearby, 8))->toBe(Geohash::encode($this->from, 8));

    $again = $engine->walkingRoute($nearby, $this->stop, 'stop-1');

    Http::assertSentCount(1);

    $row = RouteCache::query()->sole();

    expect($again->durationSeconds)->toBe(480)
        ->and($row->cache_key)->toBe(CachingGeoEngine::walkCacheKey($this->from, 'stop-1'))
        ->and((int) round(now()->diffInDays($row->expires_at)))->toBe((int) config('rafeeq.geo.walk_cache_days'));
});

it('falls back to the estimate and caches nothing when Google does not answer', function () {
    Http::fake(['routes.googleapis.com/*' => Http::response([], 500)]);

    $route = googleWalkEngine()->walkingRoute($this->from, $this->stop, 'stop-1');

    expect($route->isFallback)->toBeTrue()
        ->and(intdiv($route->durationSeconds, 60))->toBe(WalkEstimate::between($this->from, $this->stop)->minutes)
        ->and(RouteCache::query()->count())->toBe(0);
});

it('estimates a walk as Haversine × detour factor ÷ walking speed, from settings', function () {
    $metres = Haversine::between($this->from, $this->stop)->metres;

    expect(WalkEstimate::between($this->from, $this->stop)->minutes)->toBe((int) ceil($metres * 130 / 100 / 80));

    setPlatformSetting('geo.walk_meters_per_minute', 40);
    setPlatformSetting('geo.walk_detour_factor_percent', 100);

    expect(WalkEstimate::forStraightMetres(400)->minutes)->toBe(10);
});

it('answers a straight-line walk on the development engine', function () {
    $route = app(GeoQueryEngine::class)->walkingRoute($this->from, $this->stop, 'stop-1');

    expect(intdiv($route->durationSeconds, 60))->toBe(WalkEstimate::between($this->from, $this->stop)->minutes);
});
