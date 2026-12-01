<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Models\Area;
use App\Domains\Geo\Models\SafeStop;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Support\ShortLabel;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 30]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->first()->id;
    $this->paxToken = verifiedPassenger('01112223344');
    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201)->json('data.id'));
});

function rideDayAs(string $token)
{
    return test()->flushHeaders()->withToken($token);
}

it('keeps a rider who got off early on the trip for the driver, with her safe stop', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    $booking = Booking::query()->find($this->bookingId);
    SafeStop::query()->create([
        'label' => 'Ring Road · Exit 12',
        'lat' => (float) $booking->pickup_lat,
        'lng' => (float) $booking->pickup_lng - 0.004,
        'point' => new Coordinate((float) $booking->pickup_lat, (float) $booking->pickup_lng - 0.004),
        'active' => true,
    ]);
    reportPosition($this->driverToken, $this->tripId, [position((float) $booking->pickup_lat, (float) $booking->pickup_lng)])->assertSuccessful();

    expect(rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}")->assertOk()->json('data.endingEarly'))->toBe([]);

    rideDayAs($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/end-early", ['reason' => 'feeling unwell'])->assertOk();

    $trip = rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}")->assertOk()->json('data');
    $rider = $trip['endingEarly'][0];

    expect($trip['endingEarly'])->toHaveCount(1)
        ->and($rider)->toMatchArray(['bookingId' => $this->bookingId, 'pricePiastres' => (int) $booking->price_snapshot_piastres])
        ->and($rider['nextSafeStop']['label'])->toBe('Ring Road · Exit 12')
        ->and($rider['nextSafeStop'])->toHaveKeys(['etaMinutes', 'lat', 'lng'])
        ->and($rider['navigateUrl'])->toBeString()
        ->and($rider['firstName'])->not->toBeNull()
        ->and(collect($trip['stops'])->every(fn (array $stop): bool => array_key_exists('doneAtLocal', $stop)))->toBeTrue();
});

it('says when each stop was done', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $stops = rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}")->assertOk()->json('data.stops');
    $done = collect($stops)->firstWhere('done', true);

    expect(collect($stops)->where('done', false)->pluck('doneAtLocal')->filter()->all())->toBe([]);

    if ($done !== null) {
        expect($done['doneAtLocal'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');
    }
});

it('answers the cash screen on GET, with each rider’s rating, report state and the arrival', function () {
    config(['rafeeq.testing.api' => true]);
    rideDayAs($this->driverToken)->postJson("/api/v1/testing/trips/{$this->tripId}/departure", ['minutesFromNow' => 10])->assertOk();
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/drop-off", ['bookingId' => $this->bookingId])->assertOk();
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/complete")->assertOk();

    $cash = rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}/cash")->assertOk()->json('data');
    $rider = $cash['riders'][0];

    expect($cash)->toHaveKeys(['tripId', 'collectedPiastres', 'expectedPiastres', 'keepPiastres', 'feePiastres', 'next', 'arrivedAtLocal', 'arrivalDeltaMinutes', 'riders'])
        ->and($cash['arrivedAtLocal'])->not->toBeNull()
        ->and($cash['arrivalDeltaMinutes'])->toBeInt()
        ->and($rider)->toMatchArray(['bookingId' => $this->bookingId, 'ratedStars' => null, 'unpaidReported' => false, 'canReportUnpaid' => true]);

    rideDayAs($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")->assertStatus(201);

    expect(rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}/cash")->json('data.riders.0'))
        ->toMatchArray(['unpaidReported' => true, 'canReportUnpaid' => false, 'cashStatus' => 'unpaid']);
});

it('shows the stop line and the next rider on Driver Home while the run is live', function () {
    $secondToken = verifiedPassenger('01112223355', device: 'pax-2');
    approveSeat($this->driverToken, requestSeat($secondToken, $this->commuteId, [
        'scheduledTripId' => $this->tripId,
        'pickup' => ['lat' => 30.0640, 'lng' => 31.3000, 'label' => 'Rehab Mall 2'],
    ])->assertStatus(201)->json('data.id'));
    $idle = rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun');

    expect($idle['stops'])->toBe([])->and($idle['nextRider'])->toBeNull();

    underway($this->driverToken, $this->tripId);

    $live = rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun');
    $plan = rideDayAs($this->driverToken)->getJson("/api/v1/driver/trips/{$this->tripId}/plan")->assertOk()->json('data');

    expect($live['stops'])->toBe(collect($plan['stops'])->map(fn (array $stop): array => ['label' => $stop['label'], 'shortLabel' => $stop['shortLabel'], 'done' => $stop['done']])->all())
        ->and($live['nextRider'])->toHaveKeys(['firstName', 'label', 'plannedLocal']);

    $pickups = collect($plan['stops'])->where('kind', 'pickup')->values();
    $first = collect($plan['stops'])->first(fn (array $stop): bool => ! $stop['done'] && $stop['kind'] !== 'start');

    expect($live['nextRider']['label'])->toBe($pickups[1]['label'])
        ->and($live['nextRider']['label'])->not->toBe($first['label'])
        ->and($live['nextRider']['firstName'])->toBe($pickups[1]['riders'][0]['firstName']);
});

it('gives Driver Home the live bar: to the pickup, waiting, then to the drop-off', function () {
    expect(rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.live'))->toBeNull();

    underway($this->driverToken, $this->tripId);
    $name = Booking::query()->with('passenger')->find($this->bookingId)->passenger->public_first_name;

    $toPickup = rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.live');

    expect($toPickup['phase'])->toBe('to_pickup')
        ->and($toPickup['nextStop'])->toHaveKeys(['label', 'etaMinutes', 'plannedLocal'])
        ->and($toPickup['nextRiders'])->toBe([$name])
        ->and($toPickup['waitingFor'])->toBeNull()
        ->and($toPickup['onBoard'])->toBe([]);

    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);

    $waiting = rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.live');

    expect($waiting['phase'])->toBe('waiting')
        ->and($waiting['waitingFor']['firstName'])->toBe($name)
        ->and($waiting['waitingFor']['graceEndsAt'])->toBeString()
        ->and($waiting['inCar'])->toBe([]);

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $toDropoff = rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.live');

    expect($toDropoff['phase'])->toBe('to_dropoff')
        ->and($toDropoff['onBoard'])->toBe([$name])
        ->and($toDropoff['arriveEtaLocal'])->toBeString();
});

it('keeps Driver Home within its aggregate query budget while the run is live', function () {
    underway($this->driverToken, $this->tripId);
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);
    $home = fn () => rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk();
    $home();

    $queries = QueryBudget::aggregateQueries(QueryBudget::capture($home));

    expect(count($queries))->toBeLessThanOrEqual(aggregateQueryBudget('/api/v1/driver/home'), implode("\n", array_column($queries, 'sql')));
});

it('compares the arrival with this run’s own promise after its departure was moved', function () {
    config(['rafeeq.testing.api' => true]);
    rideDayAs($this->driverToken)->postJson("/api/v1/testing/trips/{$this->tripId}/departure", ['minutesFromNow' => 10])->assertOk();
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/drop-off", ['bookingId' => $this->bookingId])->assertOk();
    rideDayAs($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/complete")->assertOk();

    $delta = rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}/cash")->assertOk()->json('data.arrivalDeltaMinutes');

    expect($delta)->toBeInt()->and(abs($delta))->toBeLessThan(12 * 60);
});

it('stores a published commute’s road as a line along the way, not only its stops', function () {
    rideDayAs($this->driverToken)->getJson("/api/v1/driver/trips/{$this->tripId}/plan")->assertOk();
    $offer = CommuteOffer::query()->findOrFail($this->commuteId);
    $stops = $offer->locations()->count();
    $trip = ScheduledTrip::query()->findOrFail($this->tripId);

    expect(count(Polyline::decode($offer->route_polyline)))->toBeGreaterThan($stops)
        ->and($trip->itinerary_polyline === null || count(Polyline::decode($trip->itinerary_polyline)) > $stops + 1)->toBeTrue();
});

it('leaves the minutes to the next stop empty until the first GPS point', function () {
    underway($this->driverToken, $this->tripId);

    $home = fn () => rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.live.nextStop.etaMinutes');
    $trip = fn () => rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}")->assertOk()->json('data.nextStop.etaMinutes');

    expect($home())->toBeNull()->and($trip())->toBeNull();

    $pickup = atPickupOf($this->bookingId);
    reportPosition($this->driverToken, $this->tripId, [position($pickup['lat'] + 0.02, $pickup['lng'])])->assertOk();

    expect($home())->toBeInt()->and($trip())->toBeInt();
});

it('marks the start done once the run starts and the pickup done as it happens, on Home and the trip alike', function () {
    rideDayAs($this->driverToken)->getJson("/api/v1/driver/trips/{$this->tripId}/plan")->assertOk();
    underway($this->driverToken, $this->tripId);

    $home = fn () => rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.stops');
    $plan = fn () => collect(rideDayAs($this->driverToken)->getJson("/api/v1/driver/trips/{$this->tripId}/plan")->assertOk()->json('data.stops'));
    $trip = fn () => collect(rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}")->assertOk()->json('data.stops'));
    $pickupIndex = $plan()->search(fn (array $stop): bool => $stop['kind'] === 'pickup');

    expect($home()[0]['done'])->toBeTrue()
        ->and($plan()[0]['done'])->toBeTrue()
        ->and($trip()->firstWhere('kind', 'driver_start')['done'])->toBeTrue()
        ->and($trip()->firstWhere('kind', 'driver_start')['doneAtLocal'])->toBeString()
        ->and($home()[$pickupIndex]['done'])->toBeFalse();

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $tripPickup = $trip()->first(fn (array $stop): bool => $stop['kind'] === 'passenger_pickup' && $stop['bookingId'] === $this->bookingId);

    expect($tripPickup['done'])->toBeTrue()
        ->and($home()[$pickupIndex]['done'])->toBeTrue()
        ->and($plan()[$pickupIndex]['done'])->toBeTrue();
});

it('gives every stop list a short name: the place without its area', function () {
    Area::factory()->create(['name_en' => 'Rehab City', 'name_ar' => 'الرحاب']);
    $secondToken = verifiedPassenger('01112223355', device: 'pax-2');
    approveSeat($this->driverToken, requestSeat($secondToken, $this->commuteId, [
        'scheduledTripId' => $this->tripId,
        'pickup' => ['lat' => 30.0640, 'lng' => 31.3000, 'label' => 'Rehab Mall 2'],
    ])->assertStatus(201)->json('data.id'));
    underway($this->driverToken, $this->tripId);

    $short = fn (array $stops): ?string => collect($stops)->firstWhere('label', 'Rehab Mall 2')['shortLabel'] ?? null;

    expect($short(rideDayAs($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.stops')))->toBe('Mall 2')
        ->and($short(rideDayAs($this->driverToken)->getJson("/api/v1/driver/trips/{$this->tripId}/plan")->assertOk()->json('data.stops')))->toBe('Mall 2')
        ->and($short(rideDayAs($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}")->assertOk()->json('data.stops')))->toBe('Mall 2');
});

it('shortens a label to its place part and keeps an area name whole', function (?string $label, array $hints, ?string $short) {
    Area::factory()->create(['name_en' => 'Smart Village', 'name_ar' => 'القرية الذكية']);

    expect(ShortLabel::of($label, $hints))->toBe($short);
})->with([
    ['Rehab Gate 10', ['Rehab City'], 'Gate 10'],
    ['Smart Village B6', [], 'B6'],
    ['Rehab City', ['Rehab Gate 2'], 'Rehab City'],
    ['Rehab Gate 2', ['Rehab Gate 2', 'Smart Village B6'], 'Gate 2'],
    ['Smart Village', [], 'Smart Village'],
    ['Ring Road, Suez Road exit', [], 'Suez Road exit'],
    ['Rehab City · Gate 3', [], 'Gate 3'],
    ['Gate 3', ['Rehab City'], 'Gate 3'],
    [null, [], null],
]);
