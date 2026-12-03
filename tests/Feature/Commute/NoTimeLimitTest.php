<?php

use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Trip\Actions\SweepDelayedTripsAction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * A driver creates a trip whenever he wants (owner, 2026-12-02): no notice before the first drive,
 * riders may ask until their pickup, and the drive starts at its departure time or any time after,
 * even with nobody booked.
 */
beforeEach(function () {
    Storage::fake('documents');

    // The shipped window; tests/Pest.php widens it for the rest of the suite.
    config(['rafeeq.trip.start_window_minutes' => 0]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
});

function todaysTrip(string $driverToken, string $commuteType = 'one_time'): array
{
    $id = createCommute($driverToken, Vehicle::sole()->id, ['commuteType' => $commuteType])->assertStatus(201)->json('data.id');
    saveRoute($driverToken, $id)->assertOk();
    saveSchedule($driverToken, $id, ['daysMask' => 127, 'startDate' => '2026-09-26', 'promisedArrivalTime' => '10:15:00'])->assertOk();

    $published = test()->withToken($driverToken)->postJson("/api/v1/commutes/{$id}/publish")->assertOk()->json('data');

    return [$id, $published, ScheduledTrip::query()->where('trip_date', '2026-09-26')->sole()];
}

function originPickup(): array
{
    return ['pickup' => ['lat' => 30.0594, 'lng' => 31.4913, 'label' => 'Rehab Gate 2']];
}

it('publishes a one-time trip leaving in under half an hour, first trip today', function () {
    [, $published, $trip] = todaysTrip($this->driverToken);

    expect($published['firstTrips'])->toBe(['2026-09-26'])
        ->and($published['firstTripSkipped'])->toBeNull()
        ->and($trip->departure_local->format('H:i'))->toBe('08:27')
        ->and($trip->status)->toBe(ScheduledTripStatus::Scheduled);
});

it('starts a weekly trip today too, with no 24-hour notice', function () {
    [, $published] = todaysTrip($this->driverToken, 'recurring');

    expect($published['firstTrips'][0])->toBe('2026-09-26')
        ->and($published['firstTripSkipped'])->toBeNull();
});

it('lets a rider find and ask for a seat minutes before her pickup, not after it', function () {
    [$id, , $trip] = todaysTrip($this->driverToken);
    $rider = verifiedPassenger('01223339999', device: 'pax-1');

    $this->travelTo(CarbonImmutable::parse('2026-09-26 08:20:00', 'Africa/Cairo'));
    $rider = signIn('01223339999', 'pax-1')['session']['accessToken'];

    search($rider, ['daysMask' => 127, 'dates' => ['2026-09-26'], 'arrivalWindowStart' => '10:00:00', 'arrivalWindowEnd' => '10:30:00'])
        ->assertOk()
        ->assertJsonPath('data.0.commuteId', $id);

    $answerBy = requestSeat($rider, $id, ['scheduledTripId' => $trip->id, ...originPickup()])->assertStatus(201)->json('data.answerByLocal');
    expect($answerBy)->toBe('2026-09-26 08:27:00');

    $this->travelTo(CarbonImmutable::parse('2026-09-26 08:28:00', 'Africa/Cairo'));
    $late = verifiedPassenger('01223338888', device: 'pax-2');

    requestSeat($late, $id, ['scheduledTripId' => $trip->id, ...originPickup()])->assertJsonPath('error.code', 'BOOKING_DEADLINE_PASSED');
});

it('starts at the departure time, not before', function () {
    [, , $trip] = todaysTrip($this->driverToken);

    $this->travelTo(CarbonImmutable::parse('2026-09-26 08:20:00', 'Africa/Cairo'));
    $driver = signIn('01012345678', 'driver-1')['session']['accessToken'];

    test()->withToken($driver)->postJson("/api/v1/trips/{$trip->id}/start")->assertJsonPath('error.code', 'TRIP_TOO_EARLY_TO_START');

    $this->travelTo(CarbonImmutable::parse('2026-09-26 08:27:00', 'Africa/Cairo'));
    $driver = signIn('01012345678', 'driver-1')['session']['accessToken'];

    test()->withToken($driver)->postJson("/api/v1/trips/{$trip->id}/start")->assertStatus(201);
});

it('lets a driver nobody booked wait and start late, with no reminder or expiry', function () {
    [, , $trip] = todaysTrip($this->driverToken);

    $this->travelTo(CarbonImmutable::parse('2026-09-26 09:30:00', 'Africa/Cairo'));

    expect(app(SweepDelayedTripsAction::class)->sweep())->toBe(['reminded' => 0, 'warned' => 0, 'violations' => 0, 'expired' => 0])
        ->and($trip->fresh()->status)->toBe(ScheduledTripStatus::Scheduled);

    $driver = signIn('01012345678', 'driver-1')['session']['accessToken'];

    test()->withToken($driver)->postJson("/api/v1/trips/{$trip->id}/start")->assertStatus(201);
});

it('keeps the not-started ladder once a rider is booked', function () {
    [$id, , $trip] = todaysTrip($this->driverToken);
    $rider = verifiedPassenger('01223339999', device: 'pax-1');
    approveSeat($this->driverToken, requestSeat($rider, $id, ['scheduledTripId' => $trip->id, ...originPickup()])->assertStatus(201)->json('data.id'));

    $this->travelTo(CarbonImmutable::parse('2026-09-26 08:48:00', 'Africa/Cairo'));

    expect(app(SweepDelayedTripsAction::class)->sweep()['expired'])->toBe(1)
        ->and($trip->fresh()->status)->toBe(ScheduledTripStatus::Expired);
});

it('closes a day nobody booked or started quietly once its date has passed', function () {
    [, , $trip] = todaysTrip($this->driverToken);

    $this->travelTo(CarbonImmutable::parse('2026-09-27 00:05:00', 'Africa/Cairo'));
    app(SweepDelayedTripsAction::class)->sweep();

    $trip->refresh();

    expect($trip->status)->toBe(ScheduledTripStatus::Expired)
        ->and($trip->delay_violation_at)->toBeNull();
});
