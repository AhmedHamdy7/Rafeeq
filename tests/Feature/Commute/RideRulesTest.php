<?php

use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Enums\Gender;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->vehicleId = Vehicle::sole()->id;
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
});

function rulesAs(string $token)
{
    return test()->flushHeaders()->withToken($token);
}

it('keeps the five ride rules per trip', function () {
    $id = createCommute($this->driverToken, $this->vehicleId, ['rules' => ['noSmoking' => true, 'quiet' => true]])
        ->assertStatus(201)
        ->json('data.id');

    rulesAs($this->driverToken)->getJson("/api/v1/commutes/{$id}")
        ->assertOk()
        ->assertJsonPath('data.rules', ['whoCanRide' => 'women_only', 'noSmoking' => true, 'acOn' => true, 'quiet' => true, 'smallBags' => false]);

    rulesAs($this->driverToken)->patchJson("/api/v1/commutes/{$id}", ['rules' => ['whoCanRide' => 'everyone', 'smallBags' => true]])
        ->assertOk()
        ->assertJsonPath('data.rules.whoCanRide', 'everyone')
        ->assertJsonPath('data.rules.smallBags', true)
        ->assertJsonPath('data.rules.noSmoking', true);
});

it('refuses an unknown rule', function () {
    rulesAs($this->driverToken)->postJson('/api/v1/commutes', ['rules' => ['music' => true]])->assertStatus(422);
});

it('fills a new trip from his usual rules', function () {
    rulesAs($this->driverToken)->getJson('/api/v1/account/ride-rules')
        ->assertOk()
        ->assertJsonPath('data', ['whoCanRide' => 'everyone', 'noSmoking' => false, 'acOn' => false, 'quiet' => false, 'smallBags' => false]);

    rulesAs($this->driverToken)->putJson('/api/v1/account/ride-rules', ['noSmoking' => true, 'quiet' => true, 'acOn' => true])
        ->assertOk()
        ->assertJsonPath('data.noSmoking', true);

    $id = rulesAs($this->driverToken)->postJson('/api/v1/commutes', ['vehicleId' => $this->vehicleId])->assertStatus(201)->json('data.id');

    rulesAs($this->driverToken)->getJson("/api/v1/commutes/{$id}")
        ->assertJsonPath('data.rules', ['whoCanRide' => 'everyone', 'noSmoking' => true, 'acOn' => true, 'quiet' => true, 'smallBags' => false]);
});

it('refuses women only for a driver who is not a woman', function () {
    $this->driver->forceFill(['gender' => Gender::Man])->save();

    rulesAs($this->driverToken)->putJson('/api/v1/account/ride-rules', ['whoCanRide' => 'women_only'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'WOMEN_ONLY_NOT_ALLOWED');

    rulesAs($this->driverToken)->postJson('/api/v1/commutes', ['rules' => ['whoCanRide' => 'women_only']])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'WOMEN_ONLY_NOT_ALLOWED');
});

it('tells the booked riders when a live trip changes its rules', function () {
    $id = readyCommute($this->driverToken, $this->vehicleId);
    rulesAs($this->driverToken)->postJson("/api/v1/commutes/{$id}/publish")->assertOk();

    $trip = ScheduledTrip::query()->where('commute_offer_id', $id)->orderBy('trip_date')->firstOrFail();
    $pax = verifiedPassenger('01112223344', device: 'pax-1');
    approveSeat($this->driverToken, requestSeat($pax, $id, ['scheduledTripId' => $trip->id])->assertStatus(201)->json('data.id'));
    $rider = User::query()->where('phone_e164', '+201112223344')->sole();

    rulesAs($this->driverToken)->patchJson("/api/v1/commutes/{$id}", ['rules' => ['noSmoking' => true]])->assertOk();
    rulesAs($this->driverToken)->patchJson("/api/v1/commutes/{$id}", ['rules' => ['noSmoking' => true]])->assertOk();

    expect(Notification::query()->where('user_id', $rider->id)->where('type', 'ride_rules_changed')->where('channel', 'in_app')->count())->toBe(1);
});
