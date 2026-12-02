<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Models\IdempotencyKey;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
});

function approveWithKey(string $token, string $requestId, string $key, array $body = [])
{
    test()->flushHeaders();

    return test()->withToken($token)->withHeaders(['Idempotency-Key' => $key])
        ->postJson("/api/v1/driver/seat-requests/{$requestId}/approve", $body);
}

it('gives one booking and the same response for the same key sent twice', function () {
    $first = approveWithKey($this->driverToken, $this->requestId, 'tap-1')->assertStatus(201);
    $second = approveWithKey($this->driverToken, $this->requestId, 'tap-1')->assertStatus(201)
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($second->getContent())->toBe($first->getContent())
        ->and(Booking::query()->where('seat_request_id', $this->requestId)->count())->toBe(1)
        ->and(IdempotencyKey::query()->count())->toBe(1);
});

it('refuses the same key with a different body', function () {
    approveWithKey($this->driverToken, $this->requestId, 'tap-2')->assertStatus(201);

    approveWithKey($this->driverToken, $this->requestId, 'tap-2', ['note' => 'different'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
});

it('replays a refusal too, so a retry after a lost answer reads the same', function () {
    approveWithKey($this->driverToken, $this->requestId, 'tap-3')->assertStatus(201);

    $refused = approveWithKey($this->driverToken, $this->requestId, 'tap-4')->assertStatus(409);

    expect(approveWithKey($this->driverToken, $this->requestId, 'tap-4')->assertStatus(409)->getContent())->toBe($refused->getContent());
});

it('scopes keys to the caller', function () {
    approveWithKey($this->driverToken, $this->requestId, 'shared-key')->assertStatus(201);

    $other = test()->flushHeaders()->withToken($this->riderToken)->withHeaders(['Idempotency-Key' => 'shared-key'])
        ->postJson("/api/v1/seat-requests/{$this->requestId}/counteroffer/accept")
        ->assertHeaderMissing('Idempotent-Replayed');

    expect($other->json('error.code'))->not->toBe('IDEMPOTENCY_KEY_REUSED');
});

it('acts normally without the header', function () {
    test()->flushHeaders()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/seat-requests/{$this->requestId}/approve")->assertStatus(201);

    expect(IdempotencyKey::query()->count())->toBe(0);
});

it('takes the header on every push-callable POST that exists today', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('idempotent', $route->gatherMiddleware(), true))
        ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())
        ->sort()->values()->all();

    expect($routes)->toBe([
        'POST api/v1/bookings/{booking}/attendance',
        'POST api/v1/bookings/{booking}/seat-move/decline',
        'POST api/v1/bookings/{booking}/skip',
        'POST api/v1/change-proposals/{proposal}/respond',
        'POST api/v1/driver/seat-request-groups/{group}/approve',
        'POST api/v1/driver/seat-requests/{seatRequest}/approve',
        'POST api/v1/seat-offers/groups/{group}/accept',
        'POST api/v1/seat-offers/groups/{group}/decline',
        'POST api/v1/seat-offers/{offer}/accept',
        'POST api/v1/seat-offers/{offer}/decline',
        'POST api/v1/seat-requests/{seatRequest}/counteroffer/accept',
        'POST api/v1/seat-requests/{seatRequest}/counteroffer/keep',
        'POST api/v1/trips/{trip}/running-late',
        'POST api/v1/trips/{trip}/start',
        'POST api/v1/unpaid-rides/{unpaidRide}/paid',
    ]);
});

it('prunes keys after a day', function () {
    approveWithKey($this->driverToken, $this->requestId, 'old')->assertStatus(201);

    test()->travel(25)->hours();
    test()->artisan('model:prune', ['--model' => [IdempotencyKey::class]])->assertExitCode(0);

    expect(IdempotencyKey::query()->count())->toBe(0);
});
