<?php

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Enums\WaitTimerOutcome;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\TripWaitTimer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * The five minutes a driver waits at a gate (screen 41, Bible §7).
 *
 * 🔴 What the timer actually is: a small clock that turns an argument into a record. A
 * passenger two minutes away is not a no-show, and a driver who waits for everybody is late
 * for four other people. Before the timer, that tension was settled in the moment by
 * whoever felt strongest about it and left nothing behind — the passenger said she waited,
 * the driver said she didn't, and support had two accounts and no facts.
 *
 * So the timer never leaves on its own and never marks anybody absent. It records how long
 * was actually given.
 */
beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->first()->id;

    $this->paxToken = verifiedPassenger('01112223344');
    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, [
        'scheduledTripId' => $this->tripId,
    ])->assertStatus(201)->json('data.id'));
});

/**
 * "I've arrived" for this passenger, from exactly her pickup point unless told otherwise.
 *
 * @param  array{lat: float, lng: float}|null  $at
 */
function startTimer(string $driverToken, string $tripId, string $bookingId, ?array $at = null)
{
    return test()->withToken($driverToken)
        ->postJson("/api/v1/trips/{$tripId}/wait-timers", ['bookingId' => $bookingId, ...($at ?? atPickupOf($bookingId))]);
}

/**
 * Moves a timer's grace into the past, as if the car had been waiting for that long already.
 */
function graceStartedAgo(string $timerId, int $seconds): void
{
    TripWaitTimer::query()->whereKey($timerId)->update([
        'started_at' => now()->subSeconds($seconds),
        'grace_starts_at' => now()->subSeconds($seconds),
    ]);
}

/*
|--------------------------------------------------------------------------
| Arriving and starting the grace (TRIP-10, TRIP-11)
|--------------------------------------------------------------------------
*/

it('starts a five-minute wait for one passenger', function () {
    underway($this->driverToken, $this->tripId);

    $timer = startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(201)->json('data');

    expect($timer['graceSeconds'])->toBe(300)
        ->and($timer['arrivedAt'])->not->toBeNull()
        ->and($timer['arrivalDistanceMeters'])->toBe(0)
        ->and($timer['extendedSeconds'])->toBe(0)
        ->and($timer['canExtend'])->toBeTrue()
        ->and($timer['isRunning'])->toBeTrue()
        ->and($timer['hasExpired'])->toBeFalse()
        ->and($timer['outcome'])->toBeNull()
        // The instant to count down to, and the server's own answer at this moment — a
        // phone with a skewed clock would run to the wrong second, and this timer decides
        // whether somebody is recorded absent.
        ->and($timer['remainingSeconds'])->toBeGreaterThan(290)
        ->and($timer['expiresAt'])->not->toBeEmpty();
});

/**
 * 🔴 Copied onto the row, not read back from settings later. The grace is a policy number
 * the dashboard can change, and a dispute about this morning has to be settled against the
 * promise that was in force this morning.
 */
it('freezes the promised grace onto the timer', function () {
    underway($this->driverToken, $this->tripId);

    $timerId = startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(201)->json('data.id');

    PlatformSetting::query()->create([
        'setting_key' => 'trip.wait_grace_seconds',
        'setting_value' => 900,
        'value_type' => 'integer',
        'description' => 'A longer grace from tomorrow',
    ]);

    expect(TripWaitTimer::query()->whereKey($timerId)->sole()->grace_seconds)->toBe(300);
});

it('follows the grace from settings for a new timer', function () {
    PlatformSetting::query()->create([
        'setting_key' => 'trip.wait_grace_seconds',
        'setting_value' => 180,
        'value_type' => 'integer',
        'description' => 'Three minutes',
    ]);

    underway($this->driverToken, $this->tripId);

    expect(startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(201)->json('data.graceSeconds'))->toBe(180);
});

/**
 * 🔴 TRIP-10: the grace starts here and the fees start from the grace, so a driver must not be
 * able to say "arrived" two kilometres away and then charge somebody for not being at the kerb.
 */
it('refuses "I\'ve arrived" from further than 150 m from her pickup, and says how far', function () {
    underway($this->driverToken, $this->tripId);

    $pickup = atPickupOf($this->bookingId);

    // About 330 m north of her pickup.
    $distance = startTimer($this->driverToken, $this->tripId, $this->bookingId, ['lat' => $pickup['lat'] + 0.003, 'lng' => $pickup['lng']])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'NOT_AT_PICKUP')
        ->assertJsonPath('error.fields.radiusMeters.0', '150')
        ->json('error.fields.distanceMeters.0');

    expect((int) $distance)->toBeGreaterThan(300)->toBeLessThan(360);

    expect(TripWaitTimer::count())->toBe(0);
});

it('accepts an arrival a little way off the pin, and records the distance', function () {
    underway($this->driverToken, $this->tripId);

    $pickup = atPickupOf($this->bookingId);

    // About 100 m: a car pulled in across the road.
    $timer = startTimer($this->driverToken, $this->tripId, $this->bookingId, ['lat' => $pickup['lat'] + 0.0009, 'lng' => $pickup['lng']])
        ->assertStatus(201)->json('data');

    expect($timer['arrivalDistanceMeters'])->toBeGreaterThan(90)->toBeLessThan(110);
});

it('follows the arrival radius from settings', function () {
    PlatformSetting::query()->create([
        'setting_key' => 'trip.arrival_radius_meters',
        'setting_value' => 50,
        'value_type' => 'integer',
        'description' => 'Tighter',
    ]);

    underway($this->driverToken, $this->tripId);

    $pickup = atPickupOf($this->bookingId);

    startTimer($this->driverToken, $this->tripId, $this->bookingId, ['lat' => $pickup['lat'] + 0.0009, 'lng' => $pickup['lng']])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'NOT_AT_PICKUP');
});

/**
 * 🔴 TRIP-11: the grace runs from the LATER of the arrival and her pickup time. A driver who
 * turns up early does not start somebody's five minutes early.
 */
it('starts the grace at her pickup time when the driver arrives early', function () {
    underway($this->driverToken, $this->tripId);

    // `underway` puts the departure ten minutes from now; her pickup is at or after it.
    $timer = startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201)->json('data');

    $departure = ScheduledTrip::query()->whereKey($this->tripId)->sole()->departure_at;

    expect(CarbonImmutable::parse($timer['graceStartsAt'])->greaterThanOrEqualTo($departure->copy()->startOfSecond()))->toBeTrue()
        ->and($timer['remainingSeconds'])->toBeGreaterThan(300 + 9 * 60)
        ->and($timer['hasExpired'])->toBeFalse();
});

it('starts the grace at the arrival when the driver is late', function () {
    underway($this->driverToken, $this->tripId);
    runLeavingIn($this->tripId, -90);

    $timer = startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201)->json('data');

    expect($timer['graceStartsAt'])->toBe($timer['arrivedAt'])
        ->and($timer['remainingSeconds'])->toBeLessThanOrEqual(300)->toBeGreaterThan(290);
});

/**
 * The status endpoint is the same arrival: AT_PICKUP names the passenger and where the car is.
 */
it('records the arrival through AT_PICKUP too, and refuses it far from her pickup', function () {
    underway($this->driverToken, $this->tripId);

    $pickup = atPickupOf($this->bookingId);

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", [
        'status' => 'AT_PICKUP', 'bookingId' => $this->bookingId, 'lat' => $pickup['lat'] + 0.02, 'lng' => $pickup['lng'],
    ])->assertStatus(409)->assertJsonPath('error.code', 'NOT_AT_PICKUP');

    expect(test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", [
        'status' => 'AT_PICKUP', 'bookingId' => $this->bookingId, ...$pickup,
    ])->assertOk()->json('data.status'))->toBe('AT_PICKUP');

    expect(TripWaitTimer::sole()->arrived_at)->not->toBeNull();
});

it('needs the passenger for AT_PICKUP, and both coordinates or neither', function () {
    underway($this->driverToken, $this->tripId);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'AT_PICKUP'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['bookingId'], 'error.fields');

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'AT_PICKUP', 'bookingId' => $this->bookingId, 'lat' => 30.06])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lng'], 'error.fields');

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'AT_PICKUP', 'bookingId' => $this->bookingId])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'NO_RECENT_LOCATION');
});

it('waits 2 more minutes once per rider, and refuses a second extension', function () {
    underway($this->driverToken, $this->tripId);
    startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201);

    $extended = test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/wait-timers/{$this->bookingId}/extend")
        ->assertOk()
        ->json('data');

    expect($extended['extendedSeconds'])->toBe(120)
        ->and($extended['canExtend'])->toBeFalse()
        ->and($extended['remainingSeconds'])->toBeGreaterThan(410);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/wait-timers/{$this->bookingId}/extend")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'WAIT_ALREADY_EXTENDED');
});

it('keeps the no-show refused until the extended wait ends', function () {
    underway($this->driverToken, $this->tripId);
    $timerId = startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201)->json('data.id');

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/wait-timers/{$this->bookingId}/extend")
        ->assertOk();

    graceStartedAgo($timerId, 330);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/no-show", ['bookingId' => $this->bookingId])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'NO_SHOW_TOO_EARLY');

    graceStartedAgo($timerId, 430);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/no-show", ['bookingId' => $this->bookingId])
        ->assertOk();
});

it('reports a timer past its grace as expired, with the overrun', function () {
    underway($this->driverToken, $this->tripId);

    $timerId = startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(201)->json('data.id');

    graceStartedAgo($timerId, 7 * 60);

    $timers = test()->withToken($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}/wait-timers")
        ->assertOk()->json('data');

    expect($timers[0]['hasExpired'])->toBeTrue()
        // Negative rather than clamped: the screen keeps showing the timer with "grace
        // ended" beside it, and how long ago it ended is what the driver decides on.
        ->and($timers[0]['remainingSeconds'])->toBeLessThan(0);
});

it('refuses a second timer for the same passenger', function () {
    underway($this->driverToken, $this->tripId);

    startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201);

    startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'WAIT_TIMER_ALREADY_RUNNING');

    expect(TripWaitTimer::count())->toBe(1);
});

it('refuses to wait on a run that has not left', function () {
    runLeavingIn($this->tripId, 10);

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/start")->assertStatus(201);

    startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(409)
        ->assertJsonPath('error.fields.tripStatus.0', 'PREPARING');
});

it('refuses to wait on a run that never started', function () {
    runLeavingIn($this->tripId, 10);

    startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'TRIP_NOT_STARTED');
});

/*
|--------------------------------------------------------------------------
| How the wait ends — and there is no endpoint for it
|--------------------------------------------------------------------------
*/

/**
 * 🔴 "She's here — continue" is a CHECK-IN. One call from the driver, both records
 * consistent. A separate "stop the timer" endpoint would let them disagree, and the
 * disagreement always lands the same way: a timer left running on a passenger who was
 * marked present reads, months later, as somebody abandoned at a gate.
 */
it('closes the timer as arrived when the driver checks her in', function () {
    underway($this->driverToken, $this->tripId);
    startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201);

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $timer = TripWaitTimer::sole();

    expect($timer->outcome)->toBe(WaitTimerOutcome::Arrived)
        ->and($timer->isRunning())->toBeFalse();
});

/**
 * 🔴 And this is where `late` finally comes from. A passenger who made the run wait is
 * `late`, not `present` — and the distinction is earned by the timer, not guessed from the
 * departure time, which would mark the whole car late whenever the DRIVER was.
 */
it('records a passenger who kept the car waiting as late', function () {
    underway($this->driverToken, $this->tripId);
    $timerId = startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201)->json('data.id');
    graceStartedAgo($timerId, 60);

    expect(checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])
        ->assertOk()->json('data.status'))->toBe('LATE');

    // Still counts as having travelled, which is what Phase 8 will collect on: she was in
    // the car, and being late is not the same as not coming.
    expect(Attendance::sole()->status->travelled())->toBeTrue();
});

it('records a passenger nobody waited for as simply present', function () {
    underway($this->driverToken, $this->tripId);

    expect(checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])
        ->assertOk()->json('data.status'))->toBe('PRESENT');
});

/**
 * 🔴 TRIP-11, TRIP-16: a no-show needs the GPS-checked arrival and the end of her 5 minutes.
 */
it('calls it a no-show when the driver waited the full grace', function () {
    underway($this->driverToken, $this->tripId);
    $timerId = startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(201)->json('data.id');

    graceStartedAgo($timerId, 6 * 60);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/no-show", ['bookingId' => $this->bookingId])
        ->assertOk();

    expect(TripWaitTimer::sole()->outcome)->toBe(WaitTimerOutcome::NoShow)
        ->and(Attendance::sole()->status)->toBe(AttendanceStatus::PassengerNoShow);
});

it('refuses a no-show while the grace is still running (TRIP-11, TRIP-16)', function () {
    underway($this->driverToken, $this->tripId);
    $timerId = startTimer($this->driverToken, $this->tripId, $this->bookingId)
        ->assertStatus(201)->json('data.id');

    graceStartedAgo($timerId, 90);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/no-show", [
            'bookingId' => $this->bookingId,
            'outcome' => 'no_show',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'NO_SHOW_TOO_EARLY')
        ->assertJsonPath('error.fields.expiresAt.0', TripWaitTimer::sole()->expiresAt()->toIso8601String());

    expect(TripWaitTimer::sole()->outcome)->toBeNull()
        ->and(Attendance::sole()->status)->not->toBe(AttendanceStatus::PassengerNoShow);
});

it('refuses a no-show when arrival was never marked', function () {
    underway($this->driverToken, $this->tripId);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/no-show", ['bookingId' => $this->bookingId])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'NO_ARRIVAL_MARKED');

    expect(Attendance::sole()->status)->not->toBe(AttendanceStatus::PassengerNoShow);
});

/**
 * A run where the driver waited nine minutes for one person and left another after ninety
 * seconds is a run somebody may ask about, and this list is the answer.
 */
it('keeps the finished waits on the list', function () {
    underway($this->driverToken, $this->tripId);
    startTimer($this->driverToken, $this->tripId, $this->bookingId)->assertStatus(201);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $timers = test()->withToken($this->driverToken)->getJson("/api/v1/trips/{$this->tripId}/wait-timers")
        ->assertOk()->json('data');

    expect($timers)->toHaveCount(1)
        ->and($timers[0]['outcome'])->toBe('arrived')
        ->and($timers[0]['isRunning'])->toBeFalse()
        // The person, with the usual restraint.
        ->and($timers[0]['person'])->toHaveKey('publicFirstName')
        ->and($timers[0]['person'])->not->toHaveKey('fullName');
});

/*
|--------------------------------------------------------------------------
| Who may do what
|--------------------------------------------------------------------------
*/

/**
 * 🔒 A passenger watching a countdown of her own lateness would be told something the
 * product has no reason to tell her, and could not act on it anyway. The one useful thing —
 * that the car is waiting — belongs in a notification (Phase 12).
 */
it('does not let a passenger see or start a wait timer', function () {
    underway($this->driverToken, $this->tripId);

    test()->withToken($this->paxToken)->getJson("/api/v1/trips/{$this->tripId}/wait-timers")
        ->assertStatus(404);

    startTimer($this->paxToken, $this->tripId, $this->bookingId)->assertStatus(404);
});

it('never lets one driver wait on another driver run', function () {
    underway($this->driverToken, $this->tripId);

    fakeOtpSender();
    $otherDriver = approvedDriver(phone: '01223334455', devicePublicId: 'driver-2', seed: 2);

    startTimer($otherDriver, $this->tripId, $this->bookingId)->assertStatus(404);
});

it('refuses a timer for a booking on another day', function () {
    $second = ScheduledTrip::query()->where('id', '!=', $this->tripId)->orderBy('departure_at')->first();

    fakeOtpSender();
    $otherPax = verifiedPassenger('01223339999', device: 'pax-2');
    $otherBooking = approveSeat($this->driverToken, requestSeat($otherPax, $this->commuteId, [
        'scheduledTripId' => $second->id,
    ])->assertStatus(201)->json('data.id'));

    underway($this->driverToken, $this->tripId);

    startTimer($this->driverToken, $this->tripId, $otherBooking)->assertStatus(404);
});

it('requires a token', function () {
    test()->withoutToken()->getJson("/api/v1/trips/{$this->tripId}/wait-timers")->assertStatus(401);
    test()->withoutToken()->postJson("/api/v1/trips/{$this->tripId}/wait-timers")->assertStatus(401);
});
