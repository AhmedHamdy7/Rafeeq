<?php

use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $commute = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$commute}/publish")->assertOk();
    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->first();
    $this->paxToken = verifiedPassenger('01112223341', device: 'pax-1');
    approveSeat($this->driverToken, requestSeat($this->paxToken, $commute, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id'));
    underway($this->driverToken, $this->trip->id);
});

it('rebuilds Home within the live window while a ride is under way, even when nothing bumped the version', function (string $who, string $path) {
    $token = $who === 'driver' ? $this->driverToken : $this->paxToken;
    $etag = test()->flushHeaders()->withToken($token)->getJson($path)->assertOk()->headers->get('ETag');

    test()->travel(5)->seconds();
    test()->flushHeaders()->withToken($token)->withHeaders(['If-None-Match' => $etag])->getJson($path)->assertStatus(304);

    test()->travel((int) config('rafeeq.home.etag_live_seconds') + 1)->seconds();
    test()->flushHeaders()->withToken($token)->withHeaders(['If-None-Match' => $etag])->getJson($path)->assertOk();
})->with([
    'driver Home' => ['driver', '/api/v1/driver/home'],
    'passenger Home' => ['pax', '/api/v1/home'],
]);
