<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Shared\Support\ReadConnection;
use App\Domains\Trip\Support\LeaveNowReminders;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->token = passenger('01112223344');
    $this->user = User::query()->where('phone_e164', '+201112223344')->sole();
});

function savePlace(string $token, array $body): TestResponse
{
    return test()->flushHeaders()->withToken($token)->postJson('/api/v1/me/places', $body);
}

it('creates, lists, renames, moves and deletes her places (P-04)', function () {
    $home = savePlace($this->token, ['kind' => 'home', 'lat' => 30.06, 'lng' => 31.49, 'label' => 'Rehab Gate 2', 'areaLabel' => 'Rehab City'])
        ->assertCreated()
        ->json('data');

    expect($home)->toMatchArray(['kind' => 'home', 'name' => 'Home', 'label' => 'Rehab Gate 2', 'areaLabel' => 'Rehab City', 'placeId' => null])
        ->and(array_keys($home))->toBe(['id', 'kind', 'name', 'label', 'areaLabel', 'lat', 'lng', 'placeId']);

    savePlace($this->token, ['kind' => 'other', 'name' => 'Gym', 'lat' => 30.0, 'lng' => 31.4])->assertCreated();
    savePlace($this->token, ['kind' => 'work', 'lat' => 30.07, 'lng' => 31.02])->assertCreated();

    expect(test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/me/places')->assertOk()->json('data.*.kind'))
        ->toBe(['home', 'work', 'other']);

    $moved = test()->flushHeaders()->withToken($this->token)
        ->patchJson("/api/v1/me/places/{$home['id']}", ['name' => 'Mum', 'kind' => 'other', 'lat' => 30.1, 'lng' => 31.5])
        ->assertOk()
        ->json('data');

    expect($moved)->toMatchArray(['name' => 'Mum', 'kind' => 'other', 'lat' => 30.1, 'lng' => 31.5]);

    test()->flushHeaders()->withToken($this->token)->deleteJson("/api/v1/me/places/{$home['id']}")->assertOk();

    expect(UserPlace::query()->where('user_id', $this->user->id)->count())->toBe(2);
});

it('keeps one home and one work and names the one already saved', function (string $kind) {
    $first = savePlace($this->token, ['kind' => $kind, 'lat' => 30.06, 'lng' => 31.49])->json('data.id');

    savePlace($this->token, ['kind' => $kind, 'lat' => 30.0, 'lng' => 31.4])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PLACE_KIND_TAKEN')
        ->assertJsonPath('error.fields.placeId.0', $first);

    $other = savePlace($this->token, ['kind' => 'other', 'lat' => 30.0, 'lng' => 31.4])->json('data.id');

    test()->flushHeaders()->withToken($this->token)
        ->patchJson("/api/v1/me/places/{$other}", ['kind' => $kind])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PLACE_KIND_TAKEN');
})->with(['home', 'work']);

it('answers 404 for somebody else\'s place and never shows it to them', function () {
    $mine = savePlace($this->token, ['kind' => 'home', 'lat' => 30.06, 'lng' => 31.49])->json('data.id');
    $other = passenger('01112229999', device: 'pax-2');

    expect(test()->flushHeaders()->withToken($other)->getJson('/api/v1/me/places')->assertOk()->json('data'))->toBe([]);

    test()->flushHeaders()->withToken($other)->patchJson("/api/v1/me/places/{$mine}", ['name' => 'x'])->assertNotFound();
    test()->flushHeaders()->withToken($other)->deleteJson("/api/v1/me/places/{$mine}")->assertNotFound();
});

it('moves her home screens\' ETag when a place changes', function () {
    $before = UserState::version((string) $this->user->id, ReadConnection::primary());

    savePlace($this->token, ['kind' => 'home', 'lat' => 30.06, 'lng' => 31.49])->assertCreated();

    expect(UserState::version((string) $this->user->id, ReadConnection::primary()))->toBeGreaterThan($before);
});

it('starts the leave-now walk from her saved Home on the way there and from Work on the way back', function () {
    $request = SeatRequest::factory()->create(['passenger_user_id' => $this->user->id, 'origin_lat' => 30.1000, 'origin_lng' => 31.4900]);
    $booking = Booking::factory()->create([
        'passenger_user_id' => $this->user->id,
        'seat_request_id' => $request->id,
        'pickup_lat' => 30.0600,
        'pickup_lng' => 31.4900,
    ]);

    $fromRequest = LeaveNowReminders::walkMinutes($booking->fresh(['seatRequest', 'passenger.places']), CommuteDirection::Going);

    savePlace($this->token, ['kind' => 'home', 'lat' => 30.0610, 'lng' => 31.4900])->assertCreated();
    savePlace($this->token, ['kind' => 'work', 'lat' => 30.0700, 'lng' => 31.4900])->assertCreated();

    $loaded = $booking->fresh(['seatRequest', 'passenger.places']);

    expect(LeaveNowReminders::walkMinutes($loaded, CommuteDirection::Going))->toBeLessThan($fromRequest)
        ->and(LeaveNowReminders::walkMinutes($loaded, CommuteDirection::Going))->toBeLessThanOrEqual(2)
        ->and(LeaveNowReminders::walkMinutes($loaded, CommuteDirection::Return))->toBeGreaterThan(10);
});
