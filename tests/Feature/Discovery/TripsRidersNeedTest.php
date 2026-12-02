<?php

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Support\NearPlace;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Actions\BuildDemandTripsAction;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Notification\Models\Notification;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

function rideDemand(array $overrides = []): CommuteDemand
{
    $lat = $overrides['origin_lat'] ?? 30.0600;
    $lng = $overrides['origin_lng'] ?? 31.4900;

    return CommuteDemand::factory()->create([
        'origin_lat' => $lat,
        'origin_lng' => $lng,
        'origin_point' => new Coordinate($lat, $lng),
        'dest_lat' => 30.0714,
        'dest_lng' => 30.9716,
        'destination_point' => new Coordinate(30.0714, 30.9716),
        'days_mask' => 42,
        'preferred_arrival_start' => '07:30:00',
        'preferred_arrival_end' => '08:00:00',
        'status' => CommuteDemandStatus::Active,
        'direction' => CommuteDirection::Going,
        'origin_label' => 'Mariam home, street 9',
        ...$overrides,
    ]);
}

beforeEach(function () {
    Storage::fake('documents');
    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->whereHas('driverProfile')->sole();
});

it('groups demands into trips riders need, swaps the table in one go and never names riders (D-42)', function () {
    foreach (range(1, 3) as $i) {
        rideDemand(['origin_lat' => 30.0600 + $i * 0.0005]);
    }

    rideDemand(['origin_lat' => 30.30, 'origin_lng' => 31.20]);

    expect(app(BuildDemandTripsAction::class)->execute())->toBe(2);

    $big = DemandTrip::query()->orderByDesc('riders')->first();
    $key = $big->cluster_key;

    expect($big->riders)->toBe(3)
        ->and(json_encode($big->pickups))->not->toContain('Mariam');

    rideDemand(['origin_lat' => 30.0602]);
    app(BuildDemandTripsAction::class)->execute();

    expect(DemandTrip::query()->find($key)?->riders)->toBe(4);
});

it('lists the trips riders need most riders first, with a keyset cursor (D-43)', function () {
    foreach (range(1, 3) as $i) {
        rideDemand(['origin_lat' => 30.0600 + $i * 0.0005]);
    }

    rideDemand(['origin_lat' => 30.30, 'origin_lng' => 31.20]);
    app(BuildDemandTripsAction::class)->execute();

    $first = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/trips-riders-need')->assertOk();

    expect($first->json('data.total'))->toBe(2)
        ->and($first->json('data.items.0.riders'))->toBe(3)
        ->and($first->json('data.items.0'))->toHaveKeys(['id', 'originLabel', 'destinationLabel', 'daysMask', 'firstDriveDate', 'going', 'wayBack', 'free', 'keepPerDrivePiastres'])
        ->and($first->json('data.items.0.wayBack'))->toBeNull();

    $near = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/trips-riders-need?near=30.06,31.49')->assertOk()->json('data');

    expect($near['total'])->toBe(1);
});

it('opens one trip with pickups, a day timeline, first drives and the keep (D-44)', function () {
    rideDemand();
    app(BuildDemandTripsAction::class)->execute();
    $key = DemandTrip::query()->value('cluster_key');

    $detail = test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/driver/trips-riders-need/{$key}")->assertOk()->json('data');

    expect($detail)->toHaveKeys(['pickups', 'day', 'firstDrives', 'tooSoon', 'keep'])
        ->and($detail['firstDrives'])->not->toBeEmpty()
        ->and($detail['keep']['perWeekPiastres'])->toBe($detail['keep']['perDrivePiastres'] * 3);
});

it('drafts a trip from the riders and tells them once when it goes live (D-44, D-45)', function () {
    $demands = collect(range(1, 2))->map(fn (int $i) => rideDemand(['origin_lat' => 30.0600 + $i * 0.0005]));
    app(BuildDemandTripsAction::class)->execute();
    $key = DemandTrip::query()->value('cluster_key');

    $draft = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/trips-riders-need/{$key}/draft")->assertCreated()->json('data');
    $offer = CommuteOffer::query()->findOrFail($draft['commuteId']);

    expect($offer->status)->toBe(CommuteOfferStatus::Draft)
        ->and($offer->source_cluster_key)->toBe($key)
        ->and($draft['wayBack']['enabled'])->toBeFalse();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$offer->id}/publish")->assertOk();
    $offer->fresh()->forceFill(['status' => CommuteOfferStatus::Active])->save();

    expect(Notification::query()->where('type', 'trip_live_for_you')->where('channel', 'in_app')->pluck('user_id')->sort()->values()->all())
        ->toBe($demands->pluck('passenger_user_id')->sort()->values()->all());
});

it('fills the Drives tab and Home from the same table (D-28, D-01)', function () {
    rideDemand();
    app(BuildDemandTripsAction::class)->execute();

    $drives = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/drives')->assertOk()->json('data.ridersNeedTrip');
    $home = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data');

    expect($drives['total'])->toBe(1)
        ->and($drives['items'])->toHaveCount(1)
        ->and($home['tripsRidersNeedCount'])->toBe(1)
        ->and($home['commission'])->toHaveKeys(['percent', 'minPiastres'])
        ->and($home['ridersNearYou'])->toHaveCount(1);
});

it('reads the list within the aggregate budget', function () {
    rideDemand();
    app(BuildDemandTripsAction::class)->execute();
    test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/trips-riders-need')->assertOk();

    $queries = QueryBudget::aggregateQueries(QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/trips-riders-need')->assertOk()));

    expect(count($queries))->toBeLessThanOrEqual(AGGREGATE_QUERY_BUDGET);
});

it('draws the trip on a map: ends, pickups in road order with their own times, the line and the seat price', function () {
    foreach ([[30.0596, 31.4915], [30.0614, 31.4937], [30.0602, 31.4902]] as [$lat, $lng]) {
        Place::factory()->create(['lat' => $lat, 'lng' => $lng, 'point' => new Coordinate($lat, $lng), 'is_public' => true]);
    }
    NearPlace::forget();

    rideDemand(['origin_lat' => 30.0594, 'origin_lng' => 31.4913]);
    rideDemand(['origin_lat' => 30.0612, 'origin_lng' => 31.4935]);
    rideDemand(['origin_lat' => 30.0600, 'origin_lng' => 31.4900]);
    app(BuildDemandTripsAction::class)->execute();
    $key = DemandTrip::query()->sole()->cluster_key;

    $trip = $this->withToken($this->driverToken)->getJson("/api/v1/driver/trips-riders-need/{$key}")->assertOk()->json('data');
    $times = array_column($trip['pickups'], 'plannedLocal');
    $sorted = $times;
    sort($sorted);

    expect($trip['origin'])->toHaveKeys(['lat', 'lng'])
        ->and($trip['destination'])->toBe(['lat' => 30.07, 'lng' => 30.97])
        ->and(count(Polyline::decode($trip['polyline'])))->toBeGreaterThan(count($trip['pickups']) + 2)
        ->and($trip['pickups'])->toHaveCount(3)
        ->and($trip['pickups'][0])->toHaveKeys(['label', 'riders', 'lat', 'lng', 'plannedLocal', 'addedMinutes'])
        ->and($trip['pickups'][0]['addedMinutes'])->toBe(0)
        ->and($trip['pickups'][1]['addedMinutes'])->toBeGreaterThanOrEqual(1)
        ->and($times)->toBe($sorted)
        ->and(count(array_unique($times)))->toBeGreaterThan(1)
        ->and($trip['keep']['seats'])->toBe(3)
        ->and($trip['keep']['seatPricePiastres'])->toBeGreaterThan(0)
        ->and($trip['keep']['perDrivePiastres'])->toBeLessThan($trip['keep']['seats'] * $trip['keep']['seatPricePiastres'])
        ->and(json_encode($trip))->not->toContain('Mariam');
});

it('never shows a driver where a rider starts or ends: a public place nearby, else a point about a kilometre off', function () {
    Place::factory()->create(['lat' => 30.0640, 'lng' => 31.4950, 'point' => new Coordinate(30.0640, 31.4950), 'is_public' => true, 'name' => 'Rehab Gate 2']);
    NearPlace::forget();

    rideDemand(['origin_lat' => 30.0612, 'origin_lng' => 31.4935]);
    app(BuildDemandTripsAction::class)->execute();
    $key = DemandTrip::query()->sole()->cluster_key;

    $trip = $this->withToken($this->driverToken)->getJson("/api/v1/driver/trips-riders-need/{$key}")->assertOk()->json('data');

    expect($trip['pickups'])->toHaveCount(1)
        ->and([$trip['pickups'][0]['lat'], $trip['pickups'][0]['lng']])->toBe([30.064, 31.495])
        ->and([$trip['origin']['lat'], $trip['origin']['lng']])->toBe([30.064, 31.495])
        ->and($trip['destination'])->toBe(['lat' => 30.07, 'lng' => 30.97])
        ->and(json_encode($trip))->not->toContain('30.0612')
        ->and(json_encode($trip))->not->toContain('30.0714');
});
