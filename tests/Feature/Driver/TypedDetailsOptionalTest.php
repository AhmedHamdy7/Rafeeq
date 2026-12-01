<?php

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Driver\Actions\ReviewDriverApplicationAction;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
});

function draftCar(string $token): string
{
    return test()->withToken($token)->postJson('/api/v1/driver/vehicles', [])->assertStatus(201)->json('data.id');
}

function draftCarPaper(string $token, string $vehicleId, string $type, array $details = [])
{
    return test()->withToken($token)->postJson("/api/v1/driver/vehicles/{$vehicleId}/documents", [
        'type' => $type,
        'file' => UploadedFile::fake()->image("{$type}.jpg", 1000, 700),
        ...$details,
    ]);
}

function sendEverythingTypingNothing(string $token): string
{
    uploadVerificationDocument($token, 'driving_licence', 'licence_front')->assertStatus(201);
    uploadVerificationDocument($token, 'driving_licence', 'licence_back')->assertStatus(201);

    $vehicle = draftCar($token);
    draftCarPaper($token, $vehicle, 'registration_front')->assertStatus(201);
    draftCarPaper($token, $vehicle, 'registration_back')->assertStatus(201);
    uploadCarPhotos($token, $vehicle);

    return $vehicle;
}

it('sends an application to review when he typed nothing, from the photos alone', function () {
    $token = readyDriverApplicant();

    $vehicle = sendEverythingTypingNothing($token);

    $profile = DriverProfile::query()->sole();
    $car = Vehicle::query()->findOrFail($vehicle);

    expect($profile->status)->toBe(DriverProfileStatus::PendingReview)
        ->and($profile->national_id_hash)->toBeNull()
        ->and($profile->licence_expiry)->toBeNull()
        ->and($car->make)->toBeNull()
        ->and($car->plate_number)->toBeNull()
        ->and($car->seats)->toBeNull();
});

it('lists no typed detail as missing', function () {
    $token = readyDriverApplicant();

    $missing = test()->withToken($token)->getJson('/api/v1/driver/application')->assertOk()->json('data.missing');

    expect($missing)->not->toContain('national_id')
        ->not->toContain('licence_number')
        ->not->toContain('licence_expiry');
});

it('asks the reviewer for the licence end date when nobody typed it, then approves', function () {
    $token = readyDriverApplicant();
    sendEverythingTypingNothing($token);

    $profile = DriverProfile::query()->sole();
    $reviewer = AdminUser::factory()->create();

    expect(fn () => app(ReviewDriverApplicationAction::class)->approve($profile, $reviewer))
        ->toThrow(DomainException::class);

    $endsOn = CarbonImmutable::now()->addYears(2)->startOfDay();
    Vehicle::query()->sole()->forceFill(['approved_seats' => 3])->save();
    app(ReviewDriverApplicationAction::class)->approve($profile->refresh(), $reviewer, [], $endsOn);

    expect(DriverProfile::query()->sole())
        ->status->toBe(DriverProfileStatus::Approved)
        ->licence_expiry->toDateString()->toBe($endsOn->toDateString());
});

it('approves a driver who typed nothing through the testing call', function () {
    config(['rafeeq.testing.api' => true]);
    $token = readyDriverApplicant();
    sendEverythingTypingNothing($token);

    test()->withToken($token)->postJson('/api/v1/testing/driver/approve')
        ->assertOk()
        ->assertJsonPath('data.driverStatus', 'APPROVED');

    expect(DriverProfile::query()->sole()->licence_expiry)->not->toBeNull();
});

it('takes the licence end date sent with the licence photo', function () {
    $token = readyDriverApplicant();
    $endsOn = now()->addYears(3)->toDateString();

    test()->withToken($token)->postJson('/api/v1/account/verifications/driving_licence/documents', [
        'kind' => 'licence_front',
        'file' => UploadedFile::fake()->image('licence_front.jpg', 1200, 800),
        'expiresAt' => $endsOn,
    ])->assertStatus(201);

    expect(DriverProfile::query()->sole()->licence_expiry->toDateString())->toBe($endsOn);
});

it('keeps every typed licence field optional', function () {
    $token = readyDriverApplicant();

    test()->withToken($token)->putJson('/api/v1/driver/application/licence', [])->assertOk();
    test()->withToken($token)->putJson('/api/v1/driver/application/licence', ['licenceNumber' => 'DL-1234567'])
        ->assertOk()
        ->assertJsonPath('data.hasLicenceNumber', true)
        ->assertJsonPath('data.hasNationalId', false);
});

it('completes the draft car from what he typed with the car licence and the plate photo', function () {
    $token = readyDriverApplicant();
    $vehicle = draftCar($token);

    draftCarPaper($token, $vehicle, 'registration_front', ['make' => 'Toyota', 'model' => 'Corolla', 'colour' => 'Silver', 'seats' => 4])->assertStatus(201);
    draftCarPaper($token, $vehicle, 'car_photo_plate', ['plate' => 'ق ر ب 1234'])->assertStatus(201);

    expect(Vehicle::query()->findOrFail($vehicle))
        ->make->toBe('Toyota')
        ->model->toBe('Corolla')
        ->colour->toBe('Silver')
        ->seats->toBe(4)
        ->plate_number->toBe('ق ر ب 1234')
        ->approved_seats->toBeNull();
});

it('refuses a plate photo whose plate another car already has', function () {
    $other = readyDriverApplicant('01099990000', 'dev-2');
    draftCarPaper($other, draftCar($other), 'car_photo_plate', ['plate' => 'ABC 1234'])->assertStatus(201);

    $token = readyDriverApplicant();
    draftCarPaper($token, draftCar($token), 'car_photo_plate', ['plate' => 'abc1234'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'DRIVER_DUPLICATE_DETECTED');
});

it('reads the licence line from the date sent with the licence photo alone', function () {
    $token = signIn(phone: '01012345678', devicePublicId: 'dev-1')['session']['accessToken'];
    completeBasicProfile($token);

    test()->withToken($token)->postJson('/api/v1/account/verifications/driving_licence/documents', [
        'kind' => 'licence_front',
        'file' => UploadedFile::fake()->image('licence_front.jpg', 1200, 800),
        'expiresAt' => '2029-03-01',
    ])->assertStatus(201);
    test()->withToken($token)->postJson('/api/v1/driver/application')->assertStatus(201);

    $licence = collect(test()->withToken($token)->getJson('/api/v1/driver/verification')->assertOk()->json('data.groups'))->firstWhere('key', 'driving_licence');

    expect(DriverProfile::query()->sole()->licence_expiry)->toBeNull()
        ->and($licence['detail'])->toBe('until Mar 2029');
});
