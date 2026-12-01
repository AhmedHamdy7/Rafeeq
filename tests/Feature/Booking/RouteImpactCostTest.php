<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Jobs\RefreshRouteImpacts;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\StoredRouteImpact;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Models\RouteCache;
use App\Domains\Geo\Support\CachingGeoEngine;
use App\Domains\Geo\Support\GoogleRoutesGeoEngine;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\QueryBudget;

beforeEach(function () {
    $this->travelTo('2026-12-06 04:00:00');

    $this->driverToken = approvedDriver();
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id, ['seatsTotal' => 3]);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $days = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->limit(2)->get();
    [$this->day, $this->later] = [$days[0], $days[1]];
});

function impactAlong(float $share): array
{
    return [30.0594 + (30.0714 - 30.0594) * $share, 31.4913 + (30.9716 - 31.4913) * $share];
}

function impactRiders(ScheduledTrip $day, string $driverId, int $count): void
{
    foreach (range(1, $count) as $n) {
        [$pickupLat, $pickupLng] = impactAlong(0.1 + 0.05 * $n);
        [$dropoffLat, $dropoffLng] = impactAlong(0.6 + 0.05 * $n);
        $rider = User::factory()->woman()->create();
        $request = SeatRequest::factory()->create([
            'passenger_user_id' => $rider->id,
            'commute_offer_id' => $day->commute_offer_id,
            'scheduled_trip_id' => $day->id,
            'status' => SeatRequestStatus::Approved,
            'commitment' => SeatRequestCommitment::OneRide,
        ]);
        Booking::factory()->create([
            'scheduled_trip_id' => $day->id,
            'passenger_user_id' => $rider->id,
            'driver_profile_id' => $driverId,
            'seat_request_id' => $request->id,
            'status' => BookingStatus::Confirmed,
            'pickup_lat' => $pickupLat + 0.002 * $n,
            'pickup_lng' => $pickupLng,
            'dropoff_lat' => $dropoffLat - 0.002 * $n,
            'dropoff_lng' => $dropoffLng,
        ]);
    }
}

function impactPending(string $commuteId, ?string $tripId, string $label, float $share, array $extra = []): SeatRequest
{
    [$pickupLat, $pickupLng] = impactAlong($share);
    [$dropoffLat, $dropoffLng] = impactAlong($share + 0.5);

    return SeatRequest::factory()->create([
        'passenger_user_id' => User::factory()->woman()->create()->id,
        'commute_offer_id' => $commuteId,
        'scheduled_trip_id' => $tripId,
        'status' => SeatRequestStatus::Pending,
        'commitment' => SeatRequestCommitment::OneRide,
        'requested_pickup_label' => $label,
        'requested_pickup_lat' => $pickupLat,
        'requested_pickup_lng' => $pickupLng,
        'requested_dropoff_lat' => $dropoffLat,
        'requested_dropoff_lng' => $dropoffLng,
        ...$extra,
    ]);
}

function impactUnready(string $commuteId): void
{
    SeatRequest::query()->where('commute_offer_id', $commuteId)->where('status', 'pending')->toBase()->update(['route_impact' => null, 'route_impact_due_at' => null]);
    Cache::flush();
}

/**
 * @return array<string, array{impact: mixed, fit: mixed}>
 */
function impactRows(string $token, string $path, string $items): array
{
    $rows = [];

    foreach (test()->flushHeaders()->withToken($token)->getJson($path)->assertOk()->json($items) as $row) {
        $impact = $row['impact'];
        unset($impact['tripId']);
        $rows[$row['pickup']['label']] = ['impact' => $impact, 'fit' => $row['fit']];
    }

    ksort($rows);

    return $rows;
}

it('keeps every impact and fit figure exactly as it was', function () {
    $this->day->forceFill(['departure_at' => now()->addHours(2), 'promised_arrival_at' => now()->addHours(2)->addMinutes(50)])->save();
    impactRiders($this->day, $this->driver->id, 3);
    impactPending($this->commuteId, $this->day->id, 'A near, locked day', 0.2);
    impactPending($this->commuteId, $this->day->id, 'B far, locked day', 0.3, ['requested_pickup_lat' => 30.1400, 'requested_pickup_lng' => 31.2000]);
    impactPending($this->commuteId, $this->later->id, 'C later day', 0.25);
    impactPending($this->commuteId, null, 'D every week', 0.15, ['commitment' => SeatRequestCommitment::EveryWeek, 'requested_days_mask' => 62]);

    $saved = [
        'home' => impactRows($this->driverToken, '/api/v1/driver/home', 'data.pendingRequests.items'),
        'list' => impactRows($this->driverToken, '/api/v1/driver/seat-requests?status=PENDING', 'data'),
    ];
    impactUnready($this->commuteId);
    $live = [
        'home' => impactRows($this->driverToken, '/api/v1/driver/home', 'data.pendingRequests.items'),
        'list' => impactRows($this->driverToken, '/api/v1/driver/seat-requests?status=PENDING', 'data'),
    ];

    expect($saved)->toBe(json_decode((string) file_get_contents(__DIR__.'/route-impact-figures.json'), true))
        ->and($live)->toBe($saved);
});

function impactGoogle(): void
{
    app()->instance(GeoQueryEngine::class, new CachingGeoEngine(new GoogleRoutesGeoEngine('test-key', 'https://routes.googleapis.com/directions/v2:computeRoutes', 5)));
    RouteCache::query()->delete();
}

function impactGoogleAnswer(int $delayMs = 0): Closure
{
    return function () use ($delayMs) {
        usleep($delayMs * 1000);

        return Http::response(['routes' => [[
            'distanceMeters' => 50_000,
            'duration' => '3600s',
            'polyline' => ['encodedPolyline' => Polyline::encode([new Coordinate(30.0594, 31.4913), new Coordinate(30.0714, 30.9716)])],
        ]]]);
    };
}

function impactPendingRow(string $token): array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/home')->assertOk()->json('data.pendingRequests.items.0');
}

it('asks the route cache once per distinct route for a whole day of unready requests', function () {
    impactRiders($this->later, $this->driver->id, 3);

    foreach (range(1, 5) as $n) {
        impactPending($this->commuteId, $this->later->id, "P{$n}", 0.15 + 0.03 * $n);
    }

    test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk();
    Cache::flush();
    $saved = QueryBudget::aggregateQueries(QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()));

    impactUnready($this->commuteId);
    $queries = QueryBudget::aggregateQueries(QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()));

    $lookups = array_filter($queries, fn (array $q): bool => str_starts_with($q['sql'], 'select') && str_contains($q['sql'], '`route_cache`'));
    $hitCounts = array_filter($queries, fn (array $q): bool => str_starts_with($q['sql'], 'update `route_cache`'));
    $bookings = array_filter($queries, fn (array $q): bool => str_contains($q['sql'], 'from `bookings` where `scheduled_trip_id`'));

    expect(count($lookups))->toBe(count(array_unique(array_map(fn (array $q): string => json_encode($q['bindings']), $lookups))))
        ->and(count($hitCounts))->toBeLessThanOrEqual(1)
        ->and(count($bookings))->toBe(1)
        ->and(count($queries) - count($lookups) - count($saved))->toBeLessThanOrEqual(8)
        ->and(collect(impactRows($this->driverToken, '/api/v1/driver/seat-requests?status=PENDING', 'data'))->pluck('impact.addedMinutes')->filter(fn ($v) => $v === null)->all())->toBe([]);
});

it('reads the request list and detail from the saved figures', function () {
    impactRiders($this->later, $this->driver->id, 3);
    $request = impactPending($this->commuteId, $this->later->id, 'P1', 0.2);

    foreach (['/api/v1/driver/seat-requests?status=PENDING', "/api/v1/driver/seat-requests/{$request->id}"] as $path) {
        $queries = QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson($path)->assertOk());

        expect(array_filter($queries, fn (array $q): bool => str_contains($q['sql'], 'route_cache') || str_contains($q['sql'], 'from `bookings` where `scheduled_trip_id`')))->toBe([]);
    }
});

it('answers driver home with null figures when routing is too slow, and saves nothing', function () {
    config(['rafeeq.geo.read_budget_ms' => 300]);
    impactRiders($this->later, $this->driver->id, 3);
    $request = impactPending($this->commuteId, $this->later->id, 'P1', 0.2);
    impactPendingRow($this->driverToken);
    impactGoogle();
    Http::fake(['routes.googleapis.com/*' => impactGoogleAnswer(150)]);
    impactUnready($this->commuteId);

    $started = hrtime(true);
    $row = impactPendingRow($this->driverToken);
    $elapsedMs = (hrtime(true) - $started) / 1e6;

    expect($row['impact'])->toBeNull()
        ->and($row['fit'])->toMatchArray(['addedMinutes' => null, 'arrivesOnTime' => null, 'lateMinutes' => null, 'projectedArrivalLocal' => null])
        ->and($elapsedMs)->toBeLessThan(1500)
        ->and(SeatRequest::query()->findOrFail($request->id)->route_impact)->toBeNull()
        ->and(Cache::get('geo:provider-down'))->toBeNull()
        ->and(Http::recorded())->not->toBeEmpty()
        ->and(Http::recorded()->count())->toBeLessThan(13);
});

it('answers driver home with null figures when routing fails, asks the provider once, and saves nothing', function () {
    impactRiders($this->later, $this->driver->id, 3);
    $request = impactPending($this->commuteId, $this->later->id, 'P1', 0.2);
    impactPendingRow($this->driverToken);
    impactGoogle();
    Http::fake(['routes.googleapis.com/*' => Http::response(['error' => ['message' => 'down']], 503)]);
    impactUnready($this->commuteId);

    $row = impactPendingRow($this->driverToken);
    $listed = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?status=PENDING')->assertOk()->json('data.0');

    expect($row['impact'])->toBeNull()
        ->and($row['fit'])->toMatchArray(['addedMinutes' => null, 'arrivesOnTime' => null, 'lateMinutes' => null, 'projectedArrivalLocal' => null])
        ->and($listed['impact'])->toBeNull()
        ->and(RouteCache::query()->count())->toBe(0);
    Http::assertSentCount(1);

    Cache::forget('geo:provider-down');
    app(StoredRouteImpact::class)->refresh($this->commuteId);

    $stored = SeatRequest::query()->findOrFail($request->id);

    expect($stored->route_impact)->toBeNull()
        ->and($stored->route_impact_due_at)->toBeNull()
        ->and(RouteCache::query()->count())->toBe(0);
    Http::assertSentCount(2);
});

it('saves the figures of a new request right after answering, with nothing working the queue', function () {
    Queue::fake([RefreshRouteImpacts::class]);
    $id = requestSeat(verifiedPassenger('01112223344'), $this->commuteId, ['scheduledTripId' => $this->later->id])->assertStatus(201)->json('data.id');

    $stored = SeatRequest::query()->findOrFail($id);
    $queries = QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?status=PENDING')->assertOk());
    $listed = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?status=PENDING')->assertOk()->json('data.0.impact');

    expect($stored->route_impact)->not->toBeNull()
        ->and($stored->route_impact_due_at->isFuture())->toBeTrue()
        ->and(array_filter($queries, fn (array $q): bool => str_contains($q['sql'], 'route_cache')))->toBe([])
        ->and($listed)->toBe(StoredRouteImpact::stored($stored));
    Queue::assertPushed(RefreshRouteImpacts::class);
});
