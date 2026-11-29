<?php

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Driver\Actions\ReviewDriverApplicationAction;
use App\Domains\Driver\Actions\ReviewVehicleAction;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleRejectedItem;
use App\Domains\Driver\Enums\VehicleTier;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Verification\Enums\RejectionCode;
use App\Domains\Verification\Enums\VerificationType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = readyDriverApplicant(phone: '01012345671', devicePublicId: 'groups-1');
});

function verificationGroups(string $token): array
{
    return collect(test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/verification')->assertOk()->json('data.groups'))->keyBy('key')->all();
}

it('shows four items with named car photo slots, editable until he submits (D-07)', function () {
    $data = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/driver/verification')->assertOk()->json('data');
    $groups = collect($data['groups'])->keyBy('key');

    expect($groups->keys()->all())->toBe(['id_selfie', 'driving_licence', 'car_licence', 'car_photos'])
        ->and($groups['id_selfie']['state'])->toBe('approved')
        ->and($groups['driving_licence']['state'])->toBe('missing')
        ->and(collect($groups['car_photos']['parts'])->pluck('key')->all())->toBe(['front', 'back', 'inside', 'plate'])
        ->and(collect($groups['car_photos']['parts'])->pluck('state')->unique()->all())->toBe(['missing'])
        ->and($groups['car_photos']['editable'])->toBeTrue()
        ->and($data['expectedHours'])->toBe(24);
});

it('fills a car photo slot when that photo is added', function () {
    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/driver/vehicles', [
        'make' => 'Toyota', 'model' => 'Corolla', 'year' => 2019, 'colour' => 'Silver',
        'plateNumber' => 'ABC 7777', 'seats' => 5, 'fuelType' => 'petrol',
    ])->assertStatus(201);
    $vehicle = Vehicle::query()->sole();

    test()->flushHeaders()->withToken($this->token)->post("/api/v1/driver/vehicles/{$vehicle->id}/documents", [
        'type' => 'car_photo_front',
        'file' => UploadedFile::fake()->image('front.jpg', 1000, 700),
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $parts = collect(verificationGroups($this->token)['car_photos']['parts'])->keyBy('key');

    expect($parts['front']['state'])->not->toBe('missing')
        ->and($parts['back']['state'])->toBe('missing');
});

it('says why an item was refused, which side, and whether to retake or talk to us (D-09)', function () {
    completeDriverApplication($this->token, seed: 8);
    $profile = DriverProfile::query()->sole();

    app(ReviewDriverApplicationAction::class)->rejectVehicle($profile, Vehicle::query()->sole(), AdminUser::factory()->create(), VehicleRejectedItem::Registration, 'The name on the car licence is not yours', RejectionCode::NameMismatch, 'front');

    $carLicence = verificationGroups($this->token)['car_licence'];

    expect($carLicence['state'])->toBe('action_needed')
        ->and($carLicence['rejection'])->toBe([
            'reason' => 'The name on the car licence is not yours',
            'reasonCode' => 'name_mismatch',
            'side' => 'front',
            'canRetake' => false,
            'talkToUs' => true,
        ]);
});

function startApplicationWithoutCarPhotos(string $token): Vehicle
{
    test()->flushHeaders()->withToken($token)->putJson('/api/v1/driver/application/licence', [
        'nationalId' => '29604120100021', 'licenceNumber' => 'DL-9931221', 'licenceExpiry' => now()->addYears(3)->toDateString(),
    ])->assertOk();
    uploadVerificationDocument($token, 'driving_licence', 'licence_front')->assertStatus(201);
    uploadVerificationDocument($token, 'driving_licence', 'licence_back')->assertStatus(201);
    $id = test()->flushHeaders()->withToken($token)->postJson('/api/v1/driver/vehicles', [
        'make' => 'Toyota', 'model' => 'Corolla', 'year' => 2019, 'colour' => 'Silver',
        'plateNumber' => 'ABC 7788', 'seats' => 5, 'fuelType' => 'petrol',
    ])->assertStatus(201)->json('data.id');
    test()->flushHeaders()->withToken($token)->post("/api/v1/driver/vehicles/{$id}/documents", [
        'type' => 'registration', 'file' => UploadedFile::fake()->image('registration.jpg', 1000, 700),
    ], ['Accept' => 'application/json'])->assertStatus(201);

    return Vehicle::query()->whereKey($id)->sole();
}

it('needs all four car photos to submit, naming the ones still missing', function () {
    $vehicle = startApplicationWithoutCarPhotos($this->token);
    uploadCarPhotos($this->token, $vehicle->id, ['front', 'back']);

    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/driver/application/submit')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'DRIVER_APPLICATION_INCOMPLETE')
        ->assertJsonPath('error.fields.missing', ['car_photo_inside', 'car_photo_plate']);
});

it('submits by itself only when the last car photo is added', function () {
    $vehicle = startApplicationWithoutCarPhotos($this->token);

    expect(DriverProfile::query()->sole()->status)->toBe(DriverProfileStatus::Draft);

    uploadCarPhotos($this->token, $vehicle->id, ['front', 'back', 'inside']);

    expect(DriverProfile::query()->sole()->status)->toBe(DriverProfileStatus::Draft);

    uploadCarPhotos($this->token, $vehicle->id, ['plate']);

    expect(DriverProfile::query()->sole()->status)->toBe(DriverProfileStatus::PendingReview);
});

it('counts car photos as one of the four items, in the same states as the others', function () {
    $vehicle = startApplicationWithoutCarPhotos($this->token);
    $data = fn (): array => test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/driver/verification')->assertOk()->json('data');
    $states = fn (): array => collect($data()['groups'])->mapWithKeys(fn (array $group): array => [$group['key'] => [$group['state'], $group['editable'], $group['editableUntil']]])->all();

    expect($data()['of'])->toBe(4)
        ->and($states()['car_photos'])->toBe(['missing', true, null]);

    uploadCarPhotos($this->token, $vehicle->id, ['front', 'back', 'inside']);

    expect($states()['car_photos'])->toBe(['missing', true, null]);

    uploadCarPhotos($this->token, $vehicle->id, ['plate']);

    expect($states()['car_photos'])->toBe(['checking', false, null])
        ->and($states()['car_licence'])->toBe(['checking', false, null])
        ->and($data()['completed'])->toBe(1);

    $profile = DriverProfile::query()->sole();
    $profile->forceFill(['status' => DriverProfileStatus::Suspended->value])->save();

    expect($states()['car_photos'][0])->toBe($states()['car_licence'][0]);
});

it('reads four of four once he is approved', function () {
    completeDriverApplication($this->token, seed: 9);
    approveVerification(VerificationType::DrivingLicence);
    $profile = DriverProfile::query()->sole();
    $reviewer = AdminUser::factory()->create();
    app(ReviewVehicleAction::class)->execute(Vehicle::query()->sole(), $reviewer, 3, VehicleTier::Standard, true);
    app(ReviewDriverApplicationAction::class)->approve($profile, $reviewer);

    $data = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/driver/verification')->assertOk()->json('data');

    expect($data['completed'])->toBe(4)
        ->and($data['of'])->toBe(4)
        ->and(collect($data['groups'])->pluck('state')->unique()->all())->toBe(['approved']);
});
