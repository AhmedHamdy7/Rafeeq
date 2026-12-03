<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Support\DriverWeekRiders;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Payment\Support\DebtSettings;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->rider = User::query()->where('phone_e164', '+201112223344')->sole();
});

function m1Fields(string $token, string $path): array
{
    return test()->flushHeaders()->withToken($token)->getJson($path)->assertOk()->json('data');
}

function m1Booked(): string
{
    $requestId = requestSeat(test()->riderToken, test()->commuteId, ['scheduledTripId' => test()->trip->id])->assertStatus(201)->json('data.id');
    $bookingId = approveSeat(test()->driverToken, $requestId);
    test()->flushHeaders()->withToken(test()->riderToken)->postJson("/api/v1/seat-requests/{$requestId}/seen")->assertOk();

    return $bookingId;
}

it('words the booked card with its days, way, live ETA, alternatives, wait and pause date', function () {
    m1Booked();

    $title = m1Fields($this->riderToken, '/api/v1/home')['upNext']['homeCard']['title'];

    expect($title)->toHaveKeys(['daysMask', 'direction', 'pickupEtaAt', 'alternativesCount', 'waitedMinutes', 'pausedFrom'])
        ->and($title['direction'])->toBe('going')
        ->and($title['pickupEtaAt'])->toBeNull()
        ->and($title['alternativesCount'])->toBeNull()
        ->and($title['waitedMinutes'])->toBeNull()
        ->and($title['pausedFrom'])->toBeNull()
        ->and(m1Fields($this->riderToken, '/api/v1/rides/overview')['next']['title'])->toBe($title);
});

it('gives each booked row of this week its way', function () {
    m1Booked();
    $this->travelTo(CarbonImmutable::parse($this->trip->trip_date->toDateString().' 05:00:00', 'Africa/Cairo'));

    $items = m1Fields($this->riderToken, '/api/v1/rides/overview')['bookedThisWeek']['items'];

    expect($items)->not->toBeEmpty()
        ->and($items[0]['direction'])->toBe('going');
});

it('says whether the rider asking is verified', function () {
    requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201);

    $rider = m1Fields($this->driverToken, '/api/v1/driver/home')['upNext']['homeCard']['request']['rider'];

    expect($rider['verified'])->toBeTrue();
});

it('sends road demand with its rider count under the next drive', function () {
    $upNext = m1Fields($this->driverToken, '/api/v1/driver/home')['upNext'];

    expect($upNext['homeCard']['card']['reason'])->toBeIn(['drive_next', 'drive_today'])
        ->and($upNext['details']['roadDemand'])->toHaveKeys(['commuteId', 'extraDays', 'wayBack', 'times', 'demandCount'])
        ->and($upNext['details']['roadDemand']['demandCount'])->toBe(0);
});

it('counts the riders and the days of his settlement week', function () {
    m1Booked();
    $this->travelTo(CarbonImmutable::parse($this->trip->trip_date->toDateString().' 05:00:00', 'Africa/Cairo'));

    $week = DriverWeekRiders::of((string) $this->driver->id);

    expect($week['ridersThisWeek'])->toBe(1)
        ->and($week['daysMask'] & Weekday::of($this->trip->trip_date)->bit())->not->toBe(0);
});

it('gives the late fee percent and the day driving stops on an overdue fee', function () {
    owe((string) $this->driver->id, 22_100, weeksAgo: 1);

    $debt = m1Fields($this->driverToken, '/api/v1/driver/home')['upNext']['details']['debt'];

    expect($debt['lateFeePercent'])->toBe(DebtSettings::lateFeePercent())
        ->and(CarbonImmutable::parse($debt['stopsAt'])->greaterThan(CarbonImmutable::parse($debt['wasDueAt'])))->toBeTrue();
});

it('lists the checklist groups on Driver Home', function () {
    $groups = m1Fields($this->driverToken, '/api/v1/driver/home')['verification']['groups'];

    expect(array_column($groups, 'key'))->toBe(['id_selfie', 'driving_licence', 'car_licence', 'car_photos'])
        ->and(array_keys($groups[0]))->toBe(['key', 'state', 'detail'])
        ->and($groups[0]['detail'])->toBeNull()
        ->and($groups[1]['detail'])->toStartWith('until ')
        ->and($groups[2]['detail'])->toBe(Vehicle::sole()->plate_number);
});

it('names a rider who cancelled on the day of the run', function () {
    $bookingId = m1Booked();
    Booking::query()->whereKey($bookingId)->update([
        'status' => BookingStatus::CancelledByPassenger->value,
        'cancelled_at' => CarbonImmutable::parse($this->trip->trip_date->toDateString().' 06:00:00', 'Africa/Cairo')->utc(),
    ]);

    $cantCome = m1Fields($this->driverToken, '/api/v1/driver/home')['nextRun']['cantCome'];

    expect($cantCome)->toHaveCount(1)
        ->and($cantCome[0]['bookingId'])->toBe($bookingId)
        ->and($cantCome[0]['firstName'])->toBe($this->rider->public_first_name);
});

it('names the other person on an Activity target', function () {
    $bookingId = m1Booked();
    Notification::factory()->create(['user_id' => $this->rider->id, 'channel' => 'in_app', 'type' => 'booking_cancelled', 'data' => ['bookingId' => $bookingId]]);
    Notification::factory()->create(['user_id' => $this->driver->id, 'channel' => 'in_app', 'type' => 'booking_cancelled', 'data' => ['bookingId' => $bookingId]]);

    $mine = collect(m1Fields($this->riderToken, '/api/v1/notifications'))->firstWhere('type', 'booking_cancelled');
    $his = collect(m1Fields($this->driverToken, '/api/v1/notifications'))->firstWhere('type', 'booking_cancelled');

    expect($mine['target']['person'])->toBe(['firstName' => $this->driver->public_first_name])
        ->and($his['target']['person'])->toBe(['firstName' => $this->rider->public_first_name]);
});
