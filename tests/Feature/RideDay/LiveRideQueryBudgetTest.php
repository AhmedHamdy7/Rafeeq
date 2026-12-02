<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $commute = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$commute}/publish")->assertOk();
    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->first();

    $this->paxTokens = [];
    $this->bookingIds = [];

    foreach (['01112223341', '01112223342', '01112223343'] as $i => $phone) {
        $this->paxTokens[] = $token = verifiedPassenger($phone, device: "pax-{$i}");
        $this->bookingIds[] = approveSeat($this->driverToken, requestSeat($token, $commute, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id'));
    }

    underway($this->driverToken, $this->trip->id);
    checkIn($this->driverToken, $this->trip->id, ['bookingId' => $this->bookingIds[0]])->assertOk();
});

it('keeps each screen the app polls during a ride within its query budget', function (string $who, string $method, string $path, int $budget) {
    $token = $who === 'driver' ? $this->driverToken : $this->paxTokens[0];
    $url = str_replace(['{trip}', '{booking}'], [$this->trip->id, $this->bookingIds[0]], $path);
    $next = Booking::query()->find($this->bookingIds[2]);
    $body = $path === '/api/v1/trips/{trip}/location'
        ? ['points' => [position((float) $next->pickup_lat + 0.01, (float) $next->pickup_lng)]]
        : [];

    test()->flushHeaders()->withToken($token)->json($method, $url, $body)->assertOk();

    $queries = QueryBudget::capture(fn () => test()->flushHeaders()->withToken($token)->json($method, $url, $body)->assertOk());

    expect(count($queries))->toBeLessThanOrEqual($budget, implode("\n", array_column($queries, 'sql')));
})->with([
    'passenger Home' => ['pax', 'GET', '/api/v1/home', 18],
    'passenger booking' => ['pax', 'GET', '/api/v1/bookings/{booking}', 26],
    'passenger Rides' => ['pax', 'GET', '/api/v1/rides/overview', 17],
    'driver trip' => ['driver', 'GET', '/api/v1/trips/{trip}', 18],
    'driver Home' => ['driver', 'GET', '/api/v1/driver/home', 13],
    'driver plan' => ['driver', 'GET', '/api/v1/driver/trips/{trip}/plan', 8],
    'driver cash' => ['driver', 'GET', '/api/v1/trips/{trip}/cash', 15],
    'driver location' => ['driver', 'POST', '/api/v1/trips/{trip}/location', 18],
]);
