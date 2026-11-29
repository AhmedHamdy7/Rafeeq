<?php

use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Trip\Models\TripSession;

beforeEach(function () {
    $this->driverToken = approvedDriver();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id, ['seatsTotal' => 2]);

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->tripId = $this->trip->id;
});

function dcRider(string $driverToken, string $commuteId, string $tripId, string $phone): array
{
    $token = verifiedPassenger($phone, device: 'dc-'.$phone);
    $requestId = requestSeat($token, $commuteId, ['scheduledTripId' => $tripId])->assertStatus(201)->json('data.id');

    return ['token' => $token, 'bookingId' => approveSeat($driverToken, $requestId)];
}

function dcWaiting(string $driverToken, string $commuteId, string $tripId, string $phone): array
{
    $token = verifiedPassenger($phone, device: 'dc-'.$phone);
    $requestId = requestSeat($token, $commuteId, ['scheduledTripId' => $tripId])->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/waitlist")->assertOk();

    return ['token' => $token, 'requestId' => $requestId];
}

function dcGet(string $token, string $url)
{
    return test()->flushHeaders()->withToken($token)->getJson($url);
}

function dcPost(string $token, string $url, array $body = [])
{
    return test()->flushHeaders()->withToken($token)->postJson($url, $body);
}

it('lists the driver’s coming days oldest first, with route and seats', function () {
    dcRider($this->driverToken, $this->commuteId, $this->tripId, '01112223344');

    $rows = dcGet($this->driverToken, '/api/v1/driver/trips?scope=upcoming')->assertOk()->assertJsonStructure(['meta'])->json('data');

    expect($rows[0]['id'])->toBe($this->tripId)
        ->and($rows[0]['commuteId'])->toBe($this->commuteId)
        ->and($rows[0]['seatsTaken'])->toBe(1)
        ->and($rows[0]['passengerCount'])->toBe(1)
        ->and($rows[0]['originLabel'])->not->toBeNull()
        ->and($rows[1]['tripDate'] >= $rows[0]['tripDate'])->toBeTrue();
});

it('leaves a paused commute’s days out of the coming days', function () {
    pauseToday($this->driverToken, $this->commuteId)->assertOk();

    expect(dcGet($this->driverToken, '/api/v1/driver/trips?scope=upcoming')->assertOk()->json('data'))->toBe([]);
});

it('requires a scope and hides other drivers’ days', function () {
    dcGet($this->driverToken, '/api/v1/driver/trips')->assertStatus(422);

    $other = verifiedPassenger('01100000001', device: 'dc-other');

    expect(dcGet($other, '/api/v1/driver/trips?scope=upcoming')->assertOk()->json('data'))->toBe([]);
});

it('lists past days newest first with each result', function () {
    $days = ScheduledTrip::query()->orderBy('trip_date')->take(3)->get();

    $days[0]->forceFill(['status' => ScheduledTripStatus::Expired->value, 'expired_at' => now(), 'departure_at' => now()->subDays(3), 'departure_local' => now()->subDays(3)])->save();

    $days[1]->forceFill(['status' => ScheduledTripStatus::Completed->value, 'departure_at' => now()->subDays(2), 'departure_local' => now()->subDays(2)])->save();
    $session = new TripSession;
    $session->fill(['scheduled_trip_id' => $days[1]->id, 'started_at' => now()->subDays(2)]);
    $session->current_status = 'completed';
    $session->completed_at = now()->subDays(2)->addHour();
    $session->save();

    cancelTripDay($this->driverToken, $days[2]->id)->assertOk();

    $rows = collect(dcGet($this->driverToken, '/api/v1/driver/trips?scope=past')->assertOk()->json('data'))->keyBy('status');

    expect($rows['EXPIRED']['expiredAt'])->not->toBeNull()
        ->and($rows['COMPLETED']['durationSeconds'])->toBe(3600)
        ->and($rows['CANCELLED']['cancelledBy'])->toBe('DRIVER');
});

it('filters a driver’s bookings by commute, day and status, and names the passenger by first name', function () {
    $first = dcRider($this->driverToken, $this->commuteId, $this->tripId, '01112223344');
    $otherDay = ScheduledTrip::query()->orderBy('trip_date')->skip(1)->firstOrFail();
    dcRider($this->driverToken, $this->commuteId, $otherDay->id, '01155667788');

    driverCancelsBooking($first['bookingId'], 'Changed my plans');

    expect(dcGet($this->driverToken, "/api/v1/driver/bookings?commuteId={$this->commuteId}")->assertOk()->json('data'))->toHaveCount(2);

    $day = dcGet($this->driverToken, "/api/v1/driver/bookings?tripId={$otherDay->id}&status=confirmed")->assertOk()->json('data');

    expect($day)->toHaveCount(1)
        ->and($day[0]['passenger']['publicFirstName'])->not->toBeNull()
        ->and($day[0]['passenger'])->not->toHaveKey('phone')
        ->and($day[0]['price'])->toHaveKey('driverSharePiastres')
        ->and($day[0])->toHaveKeys(['meetingPoint', 'dropoffPoint', 'pickupEtaLocal']);

    dcGet($this->driverToken, '/api/v1/driver/bookings?status=nonsense')->assertStatus(422);
});

it('changes the seats on one published day only', function () {
    $other = ScheduledTrip::query()->orderBy('trip_date')->skip(1)->firstOrFail();

    test()->flushHeaders()->withToken($this->driverToken)->patchJson("/api/v1/driver/commutes/{$this->commuteId}/seats", [
        'seatsTotal' => 1,
        'scope' => 'only_this_occurrence',
        'scheduledTripId' => $this->tripId,
    ])->assertOk()->assertJsonPath('data.updatedDays', 1);

    expect($this->trip->refresh()->seats_total)->toBe(1)
        ->and($other->refresh()->seats_total)->toBe(2);
});

it('changes one weekday’s seats on generated days and later ones', function () {
    $sameDay = ScheduledTrip::query()->whereRaw('WEEKDAY(trip_date) = WEEKDAY(?)', [$this->trip->trip_date->toDateString()])->count();

    test()->flushHeaders()->withToken($this->driverToken)->patchJson("/api/v1/driver/commutes/{$this->commuteId}/seats", [
        'seatsTotal' => 1,
        'scope' => 'all_future_on_this_weekday',
        'scheduledTripId' => $this->tripId,
    ])->assertOk()->assertJsonPath('data.updatedDays', $sameDay);

    expect(CommuteWeekdaySchedule::query()->where('commute_offer_id', $this->commuteId)->where('seats_total', 1)->count())->toBe(1);
});

it('refuses fewer seats than are taken and more than the car has', function () {
    dcRider($this->driverToken, $this->commuteId, $this->tripId, '01112223344');
    dcRider($this->driverToken, $this->commuteId, $this->tripId, '01155667788');

    test()->flushHeaders()->withToken($this->driverToken)->patchJson("/api/v1/driver/commutes/{$this->commuteId}/seats", [
        'seatsTotal' => 1,
        'scope' => 'all_future_days',
    ])->assertStatus(409)->assertJsonPath('error.code', 'COMMUTE_SEATS_CONFLICT')->assertJsonPath('error.fields.seatsTotal.0', '2');

    expect($this->trip->refresh()->seats_total)->toBe(2);

    test()->flushHeaders()->withToken($this->driverToken)->patchJson("/api/v1/driver/commutes/{$this->commuteId}/seats", [
        'seatsTotal' => 7,
        'scope' => 'all_future_days',
    ])->assertStatus(422)->assertJsonPath('error.code', 'COMMUTE_SEATS_EXCEED_APPROVED');
});
