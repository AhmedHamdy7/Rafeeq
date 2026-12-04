<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Actions\StopExpiredLicencesAction;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\UserVerification;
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
});

function orderedDriverHome(): array
{
    return test()->flushHeaders()->withToken(test()->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data');
}

it('puts the next drive in the drive slot with its trip name', function () {
    $drive = orderedDriverHome()['drive'];

    expect($drive['reason'])->toBeIn(['drive_next', 'drive_today'])
        ->and($drive['label'])->toBeIn(['up_next', 'today'])
        ->and($drive['commuteId'])->toBe($this->commuteId)
        ->and($drive['tripId'])->not->toBeNull()
        ->and($drive['destinationLabel'])->not->toBeNull()
        ->and($drive['card']['reason'])->toBe($drive['reason'])
        ->and($drive['stopped'])->toBeNull();
});

it('keeps the drive in its slot while a request needs the driver', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');

    $home = orderedDriverHome();

    expect($home['drive']['reason'])->toBeIn(['drive_next', 'drive_today'])
        ->and($home['needsYou']['count'])->toBe(1)
        ->and($home['needsYou']['items'])->toHaveCount(1)
        ->and($home['needsYou']['items'][0]['kind'])->toBe('seat_request')
        ->and($home['needsYou']['items'][0]['id'])->toBe($requestId)
        ->and($home['needsYou']['items'][0]['commuteId'])->toBe($this->commuteId)
        ->and($home['needsYou']['items'][0]['destinationLabel'])->not->toBeNull()
        ->and($home['needsYou']['items'][0]['details']['request']['id'])->toBe($requestId);
});

it('shows a paused trip in the drive slot', function () {
    CommuteOffer::query()->whereKey($this->commuteId)->update(['operation' => 'paused', 'paused_at' => now(), 'paused_from' => now()->toDateString()]);

    $drive = orderedDriverHome()['drive'];

    expect($drive['label'])->toBe('paused')
        ->and($drive['reason'])->toBe('trip_paused')
        ->and($drive['commuteId'])->toBe($this->commuteId)
        ->and($drive['destinationLabel'])->not->toBeNull();
});

it('says the trip is stopped and puts the ended licence first (H17)', function () {
    requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201);
    owe((string) $this->driver->id, 22_100, weeksAgo: 1);
    DriverProfile::query()->whereKey($this->driver->id)->update(['licence_expiry' => now()->subDay()->toDateString()]);
    UserVerification::query()->where('user_id', $this->driver->id)->where('type', VerificationType::DrivingLicence->value)->update(['expires_at' => now()->subDay()]);
    expect(app(StopExpiredLicencesAction::class)->stop((string) $this->driver->id))->toBeTrue();

    $home = orderedDriverHome();

    expect($home['drive']['label'])->toBe('stopped')
        ->and($home['drive']['reason'])->toBe('trip_stopped')
        ->and($home['drive']['commuteId'])->toBe($this->commuteId)
        ->and($home['drive']['stopped']['reason'])->toBe('licence_expired')
        ->and($home['drive']['stopped']['sinceLocal'])->toBe(now('Africa/Cairo')->toDateString())
        ->and($home['needsYou']['items'])->toHaveCount(2)
        ->and($home['needsYou']['items'][0]['reason'])->toBe('paper_expired')
        ->and($home['needsYou']['items'][0]['details']['paper']['key'])->toBe('driving_licence')
        ->and($home['needsYou']['items'][0]['details']['paper']['endsAt'])->toBe(now()->subDay()->toDateString())
        ->and($home['needsYou']['items'][1]['reason'])->toBe('fee_overdue')
        ->and($home['needsYou']['count'])->toBe(3);
});

it('names every rider who cannot come, the evening before too', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
    $bookingId = approveSeat($this->driverToken, $requestId);
    Booking::query()->whereKey($bookingId)->update([
        'status' => BookingStatus::CancelledByPassenger->value,
        'cancel_code' => 'passenger_cancelled',
        'cancelled_at' => CarbonImmutable::parse($this->trip->trip_date->toDateString().' 20:00:00', 'Africa/Cairo')->subDay()->utc(),
    ]);

    $cantCome = orderedDriverHome()['nextRun']['cantCome'];

    expect($cantCome)->toHaveCount(1)
        ->and($cantCome[0]['bookingId'])->toBe($bookingId);
});

it('leaves out a rider who left the group', function () {
    $requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
    $bookingId = approveSeat($this->driverToken, $requestId);
    Booking::query()->whereKey($bookingId)->update([
        'status' => BookingStatus::CancelledByPassenger->value,
        'cancel_code' => 'left_group',
        'cancelled_at' => now(),
    ]);

    expect(orderedDriverHome()['nextRun']['cantCome'] ?? [])->toBeEmpty();
});
