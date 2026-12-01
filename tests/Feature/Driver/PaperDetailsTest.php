<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Driver\Actions\ReviewDriverApplicationAction;
use App\Domains\Driver\Actions\ReviewVehicleAction;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleTier;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Notification\Models\Notification;
use App\Domains\Shared\Actions\PurgeExpiredFilesAction;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\IdentityDocument;
use App\Domains\Verification\Models\UserVerification;
use App\Livewire\Admin\DriverApplications;
use App\Livewire\Admin\VerificationQueue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('documents');
});

function uploadCarPaper(string $token, string $type, array $entered = []): TestResponse
{
    return test()->flushHeaders()->withToken($token)->post('/api/v1/driver/vehicles/'.Vehicle::query()->sole()->id.'/documents', [
        'type' => $type,
        'file' => UploadedFile::fake()->image("{$type}.jpg", 1000, 700),
        ...$entered,
    ], ['Accept' => 'application/json']);
}

function uploadIdentityPaper(string $token, string $level, string $kind, array $entered = []): TestResponse
{
    return test()->flushHeaders()->withToken($token)->post("/api/v1/account/verifications/{$level}/documents", [
        'kind' => $kind,
        'file' => UploadedFile::fake()->image("{$kind}.jpg", 1000, 700),
        ...$entered,
    ], ['Accept' => 'application/json']);
}

function applicant(): string
{
    $token = readyDriverApplicant();
    completeDriverApplication($token);

    return $token;
}

function applicantWithCarLicence(array $entered): string
{
    $token = applicant();
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    uploadCarPaper($token, 'registration', $entered)->assertStatus(201);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    test()->flushHeaders()->withToken($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    return $token;
}

function approveApplicant(array $corrections = [], int $approvedSeats = 3): void
{
    $profile = DriverProfile::query()->sole();
    $reviewer = AdminUser::factory()->create();
    $vehicle = Vehicle::query()->sole();
    app(ReviewVehicleAction::class)->execute($vehicle, $reviewer, $approvedSeats, VehicleTier::Standard, true);
    app(ReviewDriverApplicationAction::class)->approve($profile, $reviewer, $corrections === [] ? [] : [$vehicle->id => $corrections]);
}

function approvedWithCarPapers(): array
{
    $token = approvedDriver();
    $vehicle = Vehicle::query()->sole();
    $vehicle->documents()->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->delete();
    VehicleDocument::factory()->create(['vehicle_id' => $vehicle->id, 'type' => 'registration', 'expires_at' => now()->addDays(20)]);

    return [$token, $vehicle];
}

function carPaper(): VehicleDocument
{
    return VehicleDocument::query()->where('type', 'registration')->sole();
}

it('keeps what he typed on the car licence, encrypted, with Latin digits (D-08)', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    $ends = now()->addMonths(10)->toDateString();

    uploadCarPaper($token, 'registration', [
        'expiresAt' => $ends, 'make' => 'Toyota', 'model' => 'Corolla', 'colour' => 'Silver', 'seats' => 5, 'plate' => 'ن ص ر ١٢٣٥',
    ])->assertStatus(201);

    expect(carPaper()->details)->toBe(['expiresAt' => $ends, 'make' => 'Toyota', 'model' => 'Corolla', 'colour' => 'Silver', 'seats' => 5, 'plate' => 'ن ص ر 1235'])
        ->and(carPaper()->expires_at->toDateString())->toBe($ends)
        ->and(carPaper()->toArray())->not->toHaveKey('details')
        ->and(DB::table('vehicle_documents')->where('id', carPaper()->id)->value('details'))->not->toContain('1235');
});

it('takes car details only with the car licence', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();

    uploadCarPaper($token, 'car_photo_front', ['plate' => 'XYZ 1', 'seats' => 4])->assertStatus(201);

    expect(VehicleDocument::query()->where('type', 'car_photo_front')->sole()->details)->toBeNull();
});

it('keeps the end date he typed on an identity paper', function () {
    $token = readyDriverApplicant();

    uploadIdentityPaper($token, 'driving_licence', 'licence_back', ['expiresAt' => '2031-05-02', 'plate' => 'XYZ 1'])->assertStatus(201);

    expect(IdentityDocument::query()->where('kind', 'licence_back')->sole()->details)->toBe(['expiresAt' => '2031-05-02']);
});

it('refuses an end date that has passed, on both uploads', function (int $daysAgo) {
    $token = applicant();
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    $ended = now('Africa/Cairo')->subDays($daysAgo)->toDateString();

    foreach ([uploadCarPaper($token, 'registration', ['expiresAt' => $ended]), uploadIdentityPaper($token, 'driving_licence', 'licence_front', ['expiresAt' => $ended])] as $response) {
        $response->assertStatus(422)->assertJsonPath('error.code', 'DOCUMENT_EXPIRED')->assertJsonPath('error.fields.expiredOn.0', $ended);
    }
})->with(['today' => 0, 'yesterday' => 1]);

it('sends every renewal to a person, who keeps him driving until the old date', function () {
    [$token, $vehicle] = approvedWithCarPapers();

    uploadCarPaper($token, 'registration', ['expiresAt' => now()->addYear()->toDateString(), 'plate' => $vehicle->plate_number, 'seats' => 4])->assertStatus(201);

    expect($vehicle->fresh()->registration_renewal_submitted_at)->not->toBeNull()
        ->and($vehicle->fresh()->verification_status)->toBe(VehicleVerificationStatus::Approved)
        ->and(carPaper()->expires_at->toDateString())->toBe(now()->addDays(20)->toDateString())
        ->and(Notification::query()->where('type', 'paper_renewed')->count())->toBe(0);
});

it('makes the plate the reviewer approves the plate riders see', function (array $corrections, string $expected) {
    applicantWithCarLicence(['plate' => 'ن ص ر 1234']);

    expect(Vehicle::query()->sole()->plate_number)->toBe('ن ص ر 1234');

    approveApplicant($corrections);

    expect(Vehicle::query()->sole()->plate_number)->toBe($expected);
})->with([
    'what he typed' => [[], 'ن ص ر 1234'],
    'the reviewer' => [['plate' => 'ن ص ر ٩٩٩٩'], 'ن ص ر 9999'],
    'a blank correction' => [['plate' => '  '], 'ن ص ر 1234'],
]);

it('applies what the reviewer corrects to the car and its licence', function () {
    applicantWithCarLicence(['make' => 'Toyta', 'seats' => 4, 'expiresAt' => now()->addMonths(10)->toDateString()]);
    $ends = now()->addMonths(8)->toDateString();

    approveApplicant(['make' => 'Kia', 'model' => 'Sportage', 'colour' => 'Black', 'seats' => '5', 'expiresAt' => $ends]);

    expect(Vehicle::query()->sole()->only(['make', 'model', 'colour']))->toBe(['make' => 'Kia', 'model' => 'Sportage', 'colour' => 'Black'])
        ->and(carPaper()->details['seats'])->toBe(5)
        ->and(carPaper()->details['make'])->toBe('Kia')
        ->and(carPaper()->expires_at->toDateString())->toBe($ends);
});

it('approves nothing when the plate belongs to another car', function () {
    applicantWithCarLicence(['plate' => 'ن ص ر 1234']);
    $mine = Vehicle::query()->sole();
    Vehicle::factory()->create(['plate_number' => 'ن ص ر 9999', 'plate_normalized' => 'نصر9999']);
    $reviewer = AdminUser::factory()->create();
    app(ReviewVehicleAction::class)->execute($mine, $reviewer, 3, VehicleTier::Standard, true);

    expect(fn () => app(ReviewDriverApplicationAction::class)->approve($mine->driverProfile, $reviewer, [$mine->id => ['plate' => 'ن ص ر 9999']]))
        ->toThrow(DomainException::class)
        ->and($mine->driverProfile->fresh()->status)->toBe(DriverProfileStatus::PendingReview)
        ->and($mine->fresh()->plate_number)->toBe('ن ص ر 1234');
});

it('tells him what the licence seats and what he offers, and lets him raise it once approved (D-08)', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    uploadCarPaper($token, 'registration', ['seats' => 4])->assertStatus(201);
    $commuteId = readyCommute($token, Vehicle::query()->sole()->id, ['seatsTotal' => 3]);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    test()->flushHeaders()->withToken($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    $verification = test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/verification')->assertOk()->json('data');

    expect([$verification['seatsOnLicence'], $verification['seatsOffered']])->toBe([4, 3]);

    approveApplicant(approvedSeats: 4);
    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();
    $seats = fn (int $total) => test()->flushHeaders()->withToken($token)->patchJson("/api/v1/driver/commutes/{$commuteId}/seats", ['seatsTotal' => $total, 'scope' => 'all_future_days']);

    $seats(4)->assertOk();
    $seats(5)->assertStatus(422)->assertJsonPath('error.code', 'COMMUTE_SEATS_EXCEED_APPROVED');
});

it('shows the reviewer what he typed, only with document access', function () {
    $token = applicant();
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    uploadCarPaper($token, 'registration', ['plate' => 'ن ص ر 7777'])->assertStatus(201);
    uploadIdentityPaper($token, 'driving_licence', 'licence_front', ['expiresAt' => '2031-05-09'])->assertStatus(201);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    test()->flushHeaders()->withToken($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)->assertSee('2031-05-09');
    Livewire::test(DriverApplications::class)->assertSee('ن ص ر 7777')->assertSee('2031-05-09');

    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(VerificationQueue::class)->assertDontSee('2031-05-09');
    Livewire::test(DriverApplications::class)->assertDontSee('ن ص ر 7777')->assertDontSee('2031-05-09');
});

it('lets the reviewer correct the car licence on the dashboard', function () {
    applicantWithCarLicence(['plate' => 'ن ص ر 7777', 'seats' => 4]);
    $vehicle = Vehicle::query()->sole();
    UserVerification::query()->whereIn('type', ['government_id', 'selfie'])->update(['status' => 'approved']);

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)
        ->set("cars.{$vehicle->id}.approvedSeats", 4)
        ->set("cars.{$vehicle->id}.plate", 'ن ص ر 8888')
        ->set("cars.{$vehicle->id}.colour", 'Black')
        ->set("cars.{$vehicle->id}.seats", 5)
        ->call('approve', $vehicle->driver_profile_id)
        ->assertHasNoErrors();

    expect($vehicle->fresh()->plate_number)->toBe('ن ص ر 8888')
        ->and($vehicle->fresh()->colour)->toBe('Black')
        ->and(carPaper()->details['seats'])->toBe(5);
});

it('refuses a correction it cannot keep', function (string $field, string|int $value) {
    applicant();
    Vehicle::factory()->create(['driver_profile_id' => DriverProfile::query()->sole()->user_id, 'is_active' => false]);
    $vehicle = Vehicle::query()->where('is_active', true)->sole();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)
        ->assertOk()
        ->set("cars.{$vehicle->id}.{$field}", $value)
        ->call('approve', $vehicle->driver_profile_id)
        ->assertHasErrors("cars.{$vehicle->id}.{$field}");

    expect(DriverProfile::query()->sole()->status)->toBe(DriverProfileStatus::PendingReview);
})->with([
    'a plate too long' => ['plate', str_repeat('A', 21)],
    'no seats' => ['seats', 0],
    'an end date that has passed' => ['expiresAt', '2020-01-01'],
]);

it('applies the reviewer date and corrections to a renewal', function () {
    [$token, $vehicle] = approvedWithCarPapers();
    uploadCarPaper($token, 'registration', ['plate' => 'ن ص ر 1111', 'seats' => 4])->assertStatus(201);
    $ends = now()->addMonths(11)->toDateString();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)
        ->set('tab', 'renewals')
        ->assertSee('ن ص ر 1111')
        ->set("renewalDates.{$vehicle->id}", $ends)
        ->set("renewalCorrections.{$vehicle->id}.plate", 'ن ص ر 2222')
        ->call('approveRenewal', $vehicle->id)
        ->assertHasNoErrors();

    expect($vehicle->fresh()->plate_number)->toBe('ن ص ر 2222')
        ->and($vehicle->fresh()->registration_renewal_submitted_at)->toBeNull()
        ->and(carPaper()->expires_at->toDateString())->toBe($ends)
        ->and(carPaper()->is_renewal)->toBeFalse()
        ->and(Notification::query()->where('type', 'paper_renewed')->count())->toBe(1);
});

it('forgets what he typed on a renewal the reviewer refuses', function () {
    [$token, $vehicle] = approvedWithCarPapers();
    uploadCarPaper($token, 'registration', ['plate' => 'ن ص ر 1111', 'seats' => 9])->assertStatus(201);

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)
        ->set("renewalReasons.{$vehicle->id}", 'The photo is too blurry to check.')
        ->call('rejectRenewal', $vehicle->id)
        ->assertHasNoErrors();

    expect(carPaper()->details)->toBeNull()
        ->and(carPaper()->is_renewal)->toBeFalse()
        ->and($vehicle->fresh()->plate_number)->not->toBe('ن ص ر 1111');
});

function levelOf(VerificationType $type): UserVerification
{
    return UserVerification::query()->where('type', $type->value)->sole();
}

it('ends an approved ID on the date he typed, unless the reviewer corrects it', function (?string $correction, string $expected) {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    $verification = levelOf(VerificationType::GovernmentId);
    $verification->documents()->first()->forceFill(['details' => ['expiresAt' => '2031-05-02']])->save();
    $verification->forceFill(['status' => 'pending'])->save();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)
        ->set("endDates.{$verification->id}", $correction)
        ->call('approve', $verification->id)
        ->assertHasNoErrors();

    expect($verification->fresh()->expires_at->toDateString())->toBe($expected);
})->with([
    'as typed' => [null, '2031-05-02'],
    'corrected' => ['2030-01-15', '2030-01-15'],
]);

it('keeps the licence end date and the one that gates driving the same when the reviewer corrects it', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    $licence = levelOf(VerificationType::DrivingLicence);
    $licence->forceFill(['status' => 'pending'])->save();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)
        ->set("endDates.{$licence->id}", '2030-01-15')
        ->call('approve', $licence->id)
        ->assertHasNoErrors();

    expect($licence->fresh()->expires_at->toDateString())->toBe('2030-01-15')
        ->and(DriverProfile::query()->sole()->licence_expiry->toDateString())->toBe('2030-01-15');
});

it('refuses a corrected end date that has passed in the verification queue', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    $licence = levelOf(VerificationType::DrivingLicence);
    $licence->forceFill(['status' => 'pending'])->save();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)
        ->set("endDates.{$licence->id}", '2020-01-01')
        ->call('approve', $licence->id)
        ->assertHasErrors("endDates.{$licence->id}");

    expect($licence->fresh()->status->value)->toBe('pending');
});

it('destroys what he typed when the paper is destroyed', function () {
    $token = applicant();
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    uploadCarPaper($token, 'registration', ['plate' => 'ن ص ر 1234'])->assertStatus(201);
    VehicleDocument::query()->update(['purge_after' => now()->subDay(), 'verification_status' => 'approved']);

    app(PurgeExpiredFilesAction::class)->execute();

    expect(DB::table('vehicle_documents')->whereNotNull('details')->count())->toBe(0);
});

it('lets the reviewer correct the licence end date while approving the application', function () {
    applicant();
    $vehicle = Vehicle::query()->sole();
    UserVerification::query()->whereIn('type', ['government_id', 'selfie'])->update(['status' => 'approved']);
    $licence = levelOf(VerificationType::DrivingLicence);

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)
        ->set("cars.{$vehicle->id}.approvedSeats", 3)
        ->set("endDates.{$licence->id}", '2030-01-15')
        ->call('approve', $vehicle->driver_profile_id)
        ->assertHasNoErrors();

    expect($licence->fresh()->expires_at->toDateString())->toBe('2030-01-15')
        ->and(DriverProfile::query()->sole()->licence_expiry->toDateString())->toBe('2030-01-15');
});

it('never ends a selfie on a date sent with it', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    $selfie = levelOf(VerificationType::Selfie);
    $selfie->documents()->first()->forceFill(['details' => ['expiresAt' => '2031-05-02']])->save();
    $selfie->forceFill(['status' => 'pending'])->save();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)->call('approve', $selfie->id)->assertHasNoErrors();

    expect($selfie->fresh()->expires_at)->toBeNull();
});

it('does not keep a lapsed end date on a renewed ID approved without one', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    $identity = levelOf(VerificationType::GovernmentId);
    $identity->forceFill(['status' => 'pending', 'expires_at' => now()->subDay()])->save();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)->call('approve', $identity->id)->assertHasNoErrors();

    expect($identity->fresh()->expires_at)->toBeNull();
});

it('puts the licence photos next to what he typed, only with document access', function () {
    applicant();
    $carUrl = route('admin.files.vehicle-document', carPaper()->id);
    $licenceUrl = route('admin.files.document', IdentityDocument::query()->where('kind', 'licence_front')->sole()->id);
    $applications = fn (): string => preg_replace('/<details.*?<\/details>/s', '', Livewire::test(DriverApplications::class)->html());

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    expect($applications())->toContain($carUrl)->toContain($licenceUrl);

    actingAsAdmin(adminWithRole(AdminRole::Support));

    expect($applications())->not->toContain($carUrl)->not->toContain($licenceUrl);
});

it('opens the renewed licence photo from the renewal card', function () {
    [$token] = approvedWithCarPapers();
    uploadCarPaper($token, 'registration', ['plate' => 'ن ص ر 1111'])->assertStatus(201);

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)->set('tab', 'renewals')->assertSeeHtml(route('admin.files.vehicle-document', carPaper()->id));
});

it('shows a renewal waiting for its check as checking, with the approved end date kept', function () {
    [$token, $vehicle] = approvedWithCarPapers();
    $typed = now()->addYear()->toDateString();

    uploadCarPaper($token, 'registration', ['expiresAt' => $typed, 'plate' => $vehicle->plate_number, 'seats' => 4])->assertStatus(201);

    $papers = collect(test()->flushHeaders()->withToken($token)->getJson("/api/v1/driver/vehicles/{$vehicle->id}")->assertOk()->json('data.papers'))->keyBy('key');

    expect($papers['car_licence'])->toMatchArray([
        'state' => 'checking',
        'endsAt' => now()->addDays(20)->toDateString(),
        'renewalEndsAt' => $typed,
    ])
        ->and($papers['driving_licence']['renewalEndsAt'])->toBeNull()
        ->and($vehicle->fresh()->verification_status)->toBe(VehicleVerificationStatus::Approved);
});
