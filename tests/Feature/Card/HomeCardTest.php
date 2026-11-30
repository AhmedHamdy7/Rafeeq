<?php

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
});

function homeOf(string $token, string $path = '/api/v1/home'): array
{
    return test()->flushHeaders()->withToken($token)->getJson($path)->assertOk()->json('data');
}

it('shows a waiting request as the passenger Home card (P3.3)', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');

    $home = homeOf($this->riderToken);

    expect($home['upNext']['label'])->toBe('up_next')
        ->and($home['upNext']['seeAllCount'])->toBe(1)
        ->and($home['upNext']['homeCard']['kind'])->toBe('seat_request')
        ->and($home['upNext']['homeCard']['id'])->toBe($requestId)
        ->and($home['upNext']['homeCard']['card']['tag'])->toBe('WAITING')
        ->and($home['upNext']['homeCard']['card']['reason'])->toBe('waiting_for_driver')
        ->and($home['upNext']['homeCard']['card']['steps'])->toBe(['requested', 'booked', 'ride_day', 'done'])
        ->and($home['upNext']['homeCard']['title']['commitment'])->toBe('one_ride')
        ->and($home['upNext']['homeCard']['stack'])->toBeNull()
        ->and($home['needsYouCount'])->toBe(0);
});

it('shows the booked ride once the driver accepts (P4.1 → P5.0)', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
    $bookingId = approveSeat($this->driverToken, $requestId);

    expect(homeOf($this->riderToken)['upNext']['homeCard']['card']['reason'])->toBe('accepted');

    test()->flushHeaders()->withToken($this->riderToken)->postJson("/api/v1/seat-requests/{$requestId}/seen")->assertOk();

    $card = homeOf($this->riderToken)['upNext']['homeCard'];

    expect($card['kind'])->toBe('booking')
        ->and($card['id'])->toBe($bookingId)
        ->and($card['card']['tag'])->toBe('BOOKED')
        ->and($card['card']['reason'])->toBeIn(['booked', 'today']);

    $journey = homeOf($this->riderToken)['nextJourney'];
    $rides = homeOf($this->riderToken, '/api/v1/rides/overview')['next'];

    expect($card['title']['driverFirstName'])->not->toBeNull()
        ->and($card['title']['driverFirstName'])->toBe($journey['driver']['publicFirstName'])
        ->and($card['title']['pickupLocal'])->toBe(substr((string) $journey['pickup']['local'], 11, 5))
        ->and($rides['title'])->toBe($card['title']);
});

it('puts a new pickup suggestion above everything that does not need her (P4.3b)', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
    SeatRequest::query()->whereKey($requestId)->update(['status' => 'counteroffered']);

    $home = homeOf($this->riderToken);

    expect($home['upNext']['homeCard']['card']['tag'])->toBe('NEEDS_YOU')
        ->and($home['upNext']['homeCard']['card']['reason'])->toBe('pickup_suggested')
        ->and($home['upNext']['homeCard']['card']['stepLabel'])->toBe('your_answer')
        ->and($home['needsYouCount'])->toBe(1);
});

it('answers upNext null when nothing waits (P4.2d)', function () {
    expect(homeOf($this->riderToken)['upNext'])->toBeNull();
});

it('puts a new request first on the driver Home (H7)', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');

    $home = homeOf($this->driverToken, '/api/v1/driver/home');

    expect($home['upNext']['label'])->toBe('needs_you')
        ->and($home['upNext']['homeCard']['kind'])->toBe('seat_request')
        ->and($home['upNext']['homeCard']['id'])->toBe($requestId)
        ->and($home['upNext']['homeCard']['card']['reason'])->toBe('request_new')
        ->and($home['upNext']['homeCard']['request']['id'])->toBe($requestId)
        ->and($home['needsYouCount'])->toBeGreaterThanOrEqual(1);
});

it('shows the next drive once nothing needs the driver (H8)', function () {
    $home = homeOf($this->driverToken, '/api/v1/driver/home');

    expect($home['upNext']['homeCard']['kind'])->toBe('drive')
        ->and($home['upNext']['homeCard']['card']['reason'])->toBeIn(['drive_next', 'drive_today'])
        ->and($home['upNext']['label'])->toBeIn(['up_next', 'today']);
});

it('shows a paused trip on the driver Home (H15)', function () {
    CommuteOffer::query()->whereKey($this->commuteId)->update(['operation' => 'paused', 'paused_at' => now(), 'paused_from' => now()->toDateString()]);

    $home = homeOf($this->driverToken, '/api/v1/driver/home');

    expect($home['upNext']['homeCard']['card']['reason'])->toBe('trip_paused')
        ->and($home['upNext']['label'])->toBe('paused');
});

it('shows an answer once, then leaves it out of Home after seen (P-16)', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->json('data.id');
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/reject", ['reasonCode' => 'car_full'])->assertOk();

    expect(homeOf($this->riderToken)['upNext']['homeCard']['card']['reason'])->toBe('declined');

    test()->flushHeaders()->withToken($this->riderToken)->postJson("/api/v1/seat-requests/{$requestId}/seen")
        ->assertOk()->assertJsonPath('data.seenAt', fn ($at) => is_string($at));

    expect(homeOf($this->riderToken)['upNext'])->toBeNull();
});

it('never hides a card that needs her answer (P-16)', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->json('data.id');
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/counteroffer", [
        'pickup' => ['lat' => 30.0630, 'lng' => 31.3300, 'label' => 'Petrol station'],
    ])->assertOk();

    test()->flushHeaders()->withToken($this->riderToken)->postJson("/api/v1/seat-requests/{$requestId}/seen")
        ->assertOk()->assertJsonPath('data.seenAt', null);

    expect(homeOf($this->riderToken)['upNext']['homeCard']['card']['tag'])->toBe('NEEDS_YOU')
        ->and(SeatRequest::query()->findOrFail($requestId)->seen_at)->toBeNull();
});

it('stacks several answers on one card with counts that match the requests (P-20)', function () {
    $second = approvedDriver(phone: '01012345699', devicePublicId: 'driver-2', seed: 2);
    $other = readyCommute($second, Vehicle::query()->latest('created_at')->orderByDesc('id')->firstOrFail()->id, schedule: ['promisedArrivalTime' => '13:00:00']);
    test()->flushHeaders()->withToken($second)->postJson("/api/v1/commutes/{$other}/publish")->assertOk();

    $waiting = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->json('data.id');
    $countered = requestSeat($this->riderToken, $other, ['scheduledTripId' => ScheduledTrip::query()->where('commute_offer_id', $other)->orderBy('trip_date')->value('id')])->assertStatus(201)->json('data.id');
    SeatRequest::query()->whereKey($countered)->update(['status' => 'counteroffered']);

    $stack = homeOf($this->riderToken)['upNext']['homeCard']['stack'];

    expect($stack['counts'])->toBe(['needsYou' => 1, 'waiting' => 1, 'accepted' => 0])
        ->and($stack['avatars'])->toHaveCount(2)
        ->and($stack['top']['id'])->toBe($countered)
        ->and(collect($stack['avatars'])->pluck('badge')->sort()->values()->all())->toBe([null, 'needs_you']);
});
