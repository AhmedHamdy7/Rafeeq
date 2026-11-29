<?php

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Driver\Actions\ReviewDriverApplicationAction;
use App\Domains\Driver\Enums\VehicleRejectedItem;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Verification\Enums\RejectionCode;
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
