<?php

use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Trip\Models\TripWaitTimer;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail()->id;
    $this->paxToken = verifiedPassenger('01223339999', device: 'pax-2');
    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201)->json('data.id'));

    runLeavingIn($this->tripId, 10);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
});

function geofenceTimers(): array
{
    return test()->flushHeaders()->withToken(test()->driverToken)->getJson('/api/v1/trips/'.test()->tripId.'/wait-timers')->assertOk()->json('data');
}

it('marks the driver arrived when the car enters the pickup geofence, and says it was GPS', function () {
    $pickup = atPickupOf($this->bookingId);

    reportPosition($this->driverToken, $this->tripId, [position($pickup['lat'] + 0.0005, $pickup['lng'])])->assertOk();

    $timer = TripWaitTimer::query()->where('booking_id', $this->bookingId)->sole();
    $listed = collect(geofenceTimers())->firstWhere('bookingId', $this->bookingId);

    expect($timer->arrival_source)->toBe('gps')
        ->and($timer->arrived_at)->not->toBeNull()
        ->and($listed['arrivalSource'])->toBe('gps')
        ->and($listed['arrivedAt'])->not->toBeNull();
});

it('starts nothing while the car is still outside the geofence', function () {
    $pickup = atPickupOf($this->bookingId);

    reportPosition($this->driverToken, $this->tripId, [position($pickup['lat'] + 0.01, $pickup['lng'])])->assertOk();

    expect(TripWaitTimer::query()->where('booking_id', $this->bookingId)->exists())->toBeFalse();
});

it('lets the tap after a GPS arrival change nothing', function () {
    $pickup = atPickupOf($this->bookingId);
    reportPosition($this->driverToken, $this->tripId, [position($pickup['lat'], $pickup['lng'])])->assertOk();
    $before = TripWaitTimer::query()->where('booking_id', $this->bookingId)->sole();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...$pickup])->assertSuccessful();

    $after = TripWaitTimer::query()->where('booking_id', $this->bookingId)->sole();

    expect($after->id)->toBe($before->id)
        ->and($after->arrival_source)->toBe('gps')
        ->and($after->arrived_at->equalTo($before->arrived_at))->toBeTrue();
});

it('records a tap arrival as a tap', function () {
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);

    expect(TripWaitTimer::query()->where('booking_id', $this->bookingId)->sole()->arrival_source)->toBe('tap');
});
