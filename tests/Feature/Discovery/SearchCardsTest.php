<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\CachingGeoEngine;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CountingGeoEngine;

beforeEach(function () {
    Storage::fake('documents');
    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->token = verifiedPassenger('01112223344');
});

it('gives each result its fit, walk estimate, new-driver flag and instant book (P-06)', function () {
    $card = search($this->token)->assertOk()->json('data.0');

    expect($card['fit'])->toHaveKeys(['summary', 'label', 'days', 'daysWithSeat', 'daysAsked'])
        ->and($card['fit']['label'])->toBe('best_walk')
        ->and($card['fit']['summary'][0])->toBe('shortest_walk')
        ->and(count($card['fit']['summary']))->toBeLessThanOrEqual(2)
        ->and($card['fit']['days'][0])->toHaveKeys(['date', 'weekday', 'state'])
        ->and($card['walkIsEstimate'])->toBeTrue()
        ->and($card['walkMinutes'])->toBeInt()
        ->and($card['isNewDriver'])->toBeTrue()
        ->and($card['instantBook'])->toBeFalse();

    CommuteOffer::query()->findOrFail($this->commuteId)->forceFill(['auto_book_enabled' => true])->save();

    expect(search($this->token)->assertOk()->json('data.0.instantBook'))->toBeTrue();
});

it('marks a full asked day and counts only the days with a seat', function () {
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->firstOrFail();
    $trip->forceFill(['seats_taken' => $trip->seats_total])->save();

    $card = search($this->token, ['dates' => [$trip->trip_date->toDateString()], 'daysMask' => 1])->assertOk()->json('data.0');

    expect($card['fit']['days'][0]['state'])->toBe('full')
        ->and($card['fit']['daysWithSeat'])->toBe(0)
        ->and($card['fit']['label'])->toBe('waiting_list')
        ->and($card['fit']['summary'])->toContain('full_on_your_days');
});

it('makes no routing call per result, and none at all on a repeated search', function () {
    $engine = new CountingGeoEngine;
    app()->instance(GeoQueryEngine::class, new CachingGeoEngine($engine));

    search($this->token)->assertOk();
    $first = $engine->routingCalls;
    search($this->token)->assertOk();

    expect($first)->toBeLessThanOrEqual(1)
        ->and($engine->routingCalls)->toBe($first);
});

it('previews the route and the count while she picks, free on a second call (P-05b)', function () {
    $engine = new CountingGeoEngine;
    app()->instance(GeoQueryEngine::class, new CachingGeoEngine($engine));
    $query = http_build_query(searchCriteria());

    $preview = test()->flushHeaders()->withToken($this->token)->getJson("/api/v1/search/commutes/preview?{$query}")->assertOk()->json('data');
    $calls = $engine->routingCalls;
    test()->flushHeaders()->withToken($this->token)->getJson("/api/v1/search/commutes/preview?{$query}")->assertOk();

    expect($preview['count'])->toBe(1)
        ->and($preview['route'])->toHaveKeys(['km', 'minutes', 'polyline'])
        ->and($preview['route']['km'])->toBeGreaterThan(0)
        ->and($engine->routingCalls)->toBe($calls);
});

it('names the nearest later window when nothing arrives in hers (P-07)', function () {
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->firstOrFail();
    $arrive = $trip->promised_arrival_at->setTimezone('Africa/Cairo');
    $early = $arrive->subMinutes(40);

    $meta = search($this->token, ['arrivalWindowStart' => $early->subMinutes(30)->format('H:i'), 'arrivalWindowEnd' => $early->format('H:i')])
        ->assertOk()->json('meta');

    expect($meta['matched'])->toBe(0)
        ->and($meta['nearestAlternative'])->toMatchArray(['count' => 1, 'minutesLater' => 60, 'arriveByLocal' => $early->addMinutes(60)->format('H:i')]);

    $none = search($this->token, ['arrivalWindowStart' => '03:00', 'arrivalWindowEnd' => '03:30'])->assertOk()->json('meta');

    expect($none['nearestAlternative'])->toBeNull();
});

it('watches the way back from a ride she has, flipped (P-08)', function () {
    $request = SeatRequest::factory()->create([
        'passenger_user_id' => User::query()->where('phone_e164', '+201112223344')->value('id'),
        'commute_offer_id' => $this->commuteId,
        'origin_lat' => 30.0602,
        'origin_lng' => 31.4915,
        'requested_days_mask' => 42,
    ]);

    $demand = test()->flushHeaders()->withToken($this->token)
        ->postJson('/api/v1/commute-demands', ['flipFromSeatRequestId' => $request->id])
        ->assertStatus(201)
        ->json('data');

    $row = CommuteDemand::query()->findOrFail($demand['id']);

    expect($demand['state'])->toBe('watching')
        ->and($row->direction->value)->toBe('return')
        ->and((float) $row->dest_lat)->toBe(30.0602)
        ->and((int) $row->days_mask)->toBe(42);

    test()->flushHeaders()->withToken($this->token)
        ->postJson('/api/v1/commute-demands', ['flipFromSeatRequestId' => $request->id])
        ->assertOk()
        ->assertJsonPath('data.id', $demand['id']);

    $other = passenger('01112229999', device: 'pax-2');
    test()->flushHeaders()->withToken($other)->postJson('/api/v1/commute-demands', ['flipFromBookingId' => Booking::factory()->create()->id])->assertNotFound();
});

it('says when a watch stopped', function () {
    $id = test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/commute-demands', searchCriteria())->assertStatus(201)->json('data.id');
    test()->flushHeaders()->withToken($this->token)->deleteJson("/api/v1/commute-demands/{$id}")->assertOk();

    $row = CommuteDemand::query()->findOrFail($id);

    expect($row->ended_at)->not->toBeNull();
});
