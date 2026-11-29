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
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Shared\Actions\PurgeExpiredFilesAction;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Verification\Contracts\DocumentReader;
use App\Domains\Verification\Models\IdentityDocument;
use App\Domains\Verification\Support\PaperRead;
use App\Livewire\Admin\DriverApplications;
use App\Livewire\Admin\VerificationQueue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\FakeDocumentReader;

beforeEach(function () {
    Storage::fake('documents');
});

function papersRead(Closure $answer): FakeDocumentReader
{
    $reader = new FakeDocumentReader($answer);
    app()->instance(DocumentReader::class, $reader);

    return $reader;
}

function uploadCarPaper(string $token, string $type, array $declared = []): TestResponse
{
    return test()->flushHeaders()->withToken($token)->post('/api/v1/driver/vehicles/'.Vehicle::query()->sole()->id.'/documents', [
        'type' => $type,
        'file' => UploadedFile::fake()->image("{$type}.jpg", 1000, 700),
        ...$declared,
    ], ['Accept' => 'application/json']);
}

function carLicence(array $with = []): PaperRead
{
    return new PaperRead(...[
        'plate' => 'ن ص ر 1234',
        'seats' => 4,
        'confidence' => 96,
        ...$with,
    ]);
}

function applicant(): string
{
    $token = readyDriverApplicant();
    completeDriverApplication($token);

    return $token;
}

function approveApplicant(array $plates = [], int $approvedSeats = 3): void
{
    $profile = DriverProfile::query()->sole();
    $reviewer = AdminUser::factory()->create();
    app(ReviewVehicleAction::class)->execute(Vehicle::query()->sole(), $reviewer, $approvedSeats, VehicleTier::Standard, true);
    app(ReviewDriverApplicationAction::class)->approve($profile, $reviewer, $plates);
}

it('keeps what was read beside what he corrected, on a car paper', function () {
    papersRead(fn (): PaperRead => carLicence(['expiresOn' => now()->addYear()->toDateString()]));
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    $vehicle = Vehicle::query()->sole();
    $vehicle->driverProfile->forceFill(['status' => DriverProfileStatus::Draft->value])->save();

    uploadCarPaper($token, 'registration', [
        'declaredPlate' => 'ن ص ر ١٢٣٥',
        'declaredSeats' => 5,
        'declaredExpiresOn' => now()->addMonths(10)->toDateString(),
        'readPlate' => 'FAKE 1',
    ])->assertStatus(201);

    $document = VehicleDocument::query()->where('type', 'registration')->sole();

    expect($document->declared_payload)->toBe(['expiresOn' => now()->addMonths(10)->toDateString(), 'seats' => 5, 'plate' => 'ن ص ر 1235'])
        ->and($document->ocr_payload['fields']['plate'])->toBe('ن ص ر 1234')
        ->and($document->ocr_payload['confidence'])->toBe(96)
        ->and($document->read_at)->not->toBeNull()
        ->and($document->expires_at->toDateString())->toBe(now()->addMonths(10)->toDateString())
        ->and(DB::table('vehicle_documents')->where('id', $document->id)->value('declared_payload'))->not->toContain('1235');
});

it('keeps both values on an identity paper too, and re-reads it on the queue', function () {
    $reader = papersRead(fn (string $kind): PaperRead => new PaperRead(expiresOn: '2031-05-01', confidence: 91));
    $token = readyDriverApplicant();

    test()->flushHeaders()->withToken($token)->post('/api/v1/account/verifications/driving_licence/documents', [
        'kind' => 'licence_back',
        'file' => UploadedFile::fake()->image('back.jpg', 1000, 700),
        'declaredExpiresOn' => '2031-05-02',
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $document = IdentityDocument::query()->where('kind', 'licence_back')->sole();

    expect($document->declared_payload)->toBe(['expiresOn' => '2031-05-02'])
        ->and($document->ocr_payload['fields']['expiresOn'])->toBe('2031-05-01')
        ->and($reader->calls)->toContain(['reread', 'driving_licence', 'back']);
});

it('refuses a corrected end date that has passed, on both uploads', function () {
    $token = applicant();
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    $ended = now()->subDay()->toDateString();

    uploadCarPaper($token, 'registration', ['declaredExpiresOn' => $ended])
        ->assertStatus(422)->assertJsonPath('error.code', 'DOCUMENT_EXPIRED')->assertJsonPath('error.fields.expiredOn.0', $ended);

    test()->flushHeaders()->withToken($token)->post('/api/v1/account/verifications/driving_licence/documents', [
        'kind' => 'licence_front',
        'file' => UploadedFile::fake()->image('front.jpg', 1000, 700),
        'declaredExpiresOn' => $ended,
    ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('error.code', 'DOCUMENT_EXPIRED');
});

it('still takes the upload when the careful re-read fails', function () {
    app()->instance(DocumentReader::class, new FakeDocumentReader(fn (): PaperRead => throw new RuntimeException('down')));

    $token = applicant();

    expect(VehicleDocument::query()->where('type', 'registration')->sole()->ocr_payload)->toBeNull();
});

it('makes the plate read from the car licence the plate riders see, once approved', function () {
    papersRead(fn (string $kind): PaperRead => $kind === 'car_licence' ? carLicence() : PaperRead::nothing());
    applicant();

    expect(Vehicle::query()->sole()->plate_number)->toBe('ABC 1235');

    approveApplicant();

    expect(Vehicle::query()->sole()->plate_number)->toBe('ن ص ر 1234')
        ->and(Vehicle::query()->sole()->plate_normalized)->toBe('نصر1234');
});

it('prefers his correction to the read, and the reviewer to both', function (array $plates, string $expected) {
    papersRead(fn (string $kind): PaperRead => $kind === 'car_licence' ? carLicence() : PaperRead::nothing());
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    uploadCarPaper($token, 'registration', ['declaredPlate' => 'ن ص ر 1235'])->assertStatus(201);
    $id = Vehicle::query()->sole()->id;

    approveApplicant($plates === [] ? [] : [$id => $plates[0]]);

    expect(Vehicle::query()->sole()->plate_number)->toBe($expected);
})->with([
    'his correction' => [[], 'ن ص ر 1235'],
    'the reviewer' => [['ن ص ر 9999'], 'ن ص ر 9999'],
]);

it('approves nothing when the licence plate belongs to another car', function () {
    papersRead(fn (string $kind): PaperRead => $kind === 'car_licence' ? carLicence() : PaperRead::nothing());
    applicant();
    $mine = Vehicle::query()->sole();
    Vehicle::factory()->create(['plate_number' => 'ن ص ر 1234', 'plate_normalized' => 'نصر1234']);
    $reviewer = AdminUser::factory()->create();
    app(ReviewVehicleAction::class)->execute($mine, $reviewer, 3, VehicleTier::Standard, true);

    expect(fn () => app(ReviewDriverApplicationAction::class)->approve($mine->driverProfile, $reviewer))
        ->toThrow(DomainException::class)
        ->and($mine->driverProfile->fresh()->status)->toBe(DriverProfileStatus::PendingReview)
        ->and($mine->fresh()->plate_number)->toBe('ABC 1235');
});

function approvedWithCarPapers(array $types = ['registration']): array
{
    $token = approvedDriver();
    $vehicle = Vehicle::query()->sole();
    $vehicle->documents()->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->delete();

    foreach ($types as $type) {
        VehicleDocument::factory()->create(['vehicle_id' => $vehicle->id, 'type' => $type, 'expires_at' => now()->addDays(20)]);
    }

    $name = User::query()->findOrFail($vehicle->driver_profile_id)->full_name;

    return [$token, $vehicle, $name];
}

function renewalRead(string $name, Vehicle $vehicle, array $with = []): PaperRead
{
    return new PaperRead(...[
        'expiresOn' => now()->addYear()->toDateString(),
        'plate' => $vehicle->plate_number,
        'make' => 'toyota',
        'seats' => 4,
        'confidence' => 96,
        'text' => "المالك {$name}",
        ...$with,
    ]);
}

it('approves a clear renewal by itself and tells him the new date', function () {
    [$token, $vehicle, $name] = approvedWithCarPapers();
    papersRead(fn (): PaperRead => renewalRead($name, $vehicle));

    uploadCarPaper($token, 'registration')->assertStatus(201);

    $document = VehicleDocument::query()->where('type', 'registration')->sole();

    expect($vehicle->fresh()->registration_renewal_submitted_at)->toBeNull()
        ->and($vehicle->fresh()->verification_status)->toBe(VehicleVerificationStatus::Approved)
        ->and($document->expires_at->toDateString())->toBe(now()->addYear()->toDateString())
        ->and($document->is_renewal)->toBeFalse()
        ->and(Notification::query()->where('type', 'paper_renewed')->count())->toBe(1);
});

it('waits for both sides before approving a two-sided renewal', function () {
    [$token, $vehicle, $name] = approvedWithCarPapers(['registration_front', 'registration_back']);
    papersRead(fn (string $kind, string $side): PaperRead => $side === 'front'
        ? renewalRead($name, $vehicle, ['expiresOn' => null])
        : new PaperRead(expiresOn: now()->addYear()->toDateString(), confidence: 94));

    uploadCarPaper($token, 'registration_front')->assertStatus(201);

    expect($vehicle->fresh()->registration_renewal_submitted_at)->not->toBeNull();

    uploadCarPaper($token, 'registration_back')->assertStatus(201);

    expect($vehicle->fresh()->registration_renewal_submitted_at)->toBeNull()
        ->and(VehicleDocument::query()->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->get()->map(fn ($d) => $d->expires_at->toDateString())->unique()->all())
        ->toBe([now()->addYear()->toDateString()]);
});

it('leaves any doubtful renewal to a person', function (array $change, array $declared) {
    [$token, $vehicle, $name] = approvedWithCarPapers();
    $change = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $change);
    papersRead(fn (): PaperRead => renewalRead($name, $vehicle, $change));

    uploadCarPaper($token, 'registration', $declared)->assertStatus(201);

    expect($vehicle->fresh()->registration_renewal_submitted_at)->not->toBeNull()
        ->and(Notification::query()->where('type', 'paper_renewed')->count())->toBe(0)
        ->and(VehicleDocument::query()->where('type', 'registration')->sole()->expires_at->toDateString())->toBe(now()->addDays(20)->toDateString());
})->with([
    'not sure enough' => [['confidence' => 89], []],
    'no end date' => [['expiresOn' => null], []],
    'end date not later' => [['expiresOn' => fn () => now()->addDays(20)->toDateString()], []],
    'another plate' => [['plate' => 'XYZ 1'], []],
    'no plate' => [['plate' => null], []],
    'another name' => [['text' => 'المالك شخص آخر'], []],
    'another make' => [['make' => 'Kia'], []],
    'another colour' => [['colour' => 'Red'], []],
    'fewer seats than approved' => [['seats' => 2], []],
    'he disagrees with the read' => [[], ['declaredPlate' => 'XYZ 1']],
]);

it('leaves the renewal to a person when the approved paper had no end date', function () {
    [$token, $vehicle, $name] = approvedWithCarPapers();
    VehicleDocument::query()->where('vehicle_id', $vehicle->id)->update(['expires_at' => null]);
    papersRead(fn (): PaperRead => renewalRead($name, $vehicle));

    uploadCarPaper($token, 'registration')->assertStatus(201);

    expect($vehicle->fresh()->registration_renewal_submitted_at)->not->toBeNull();
});

it('tells him what the licence seats and what he offers, and lets him raise it once approved (D-08)', function () {
    papersRead(fn (string $kind): PaperRead => $kind === 'car_licence' ? carLicence() : PaperRead::nothing());
    $token = applicant();
    $commuteId = readyCommute($token, Vehicle::query()->sole()->id, ['seatsTotal' => 3]);

    $read = test()->flushHeaders()->withToken($token)->post('/api/v1/driver/documents/read', [
        'kind' => 'car_licence', 'side' => 'front', 'image' => UploadedFile::fake()->image('car.jpg', 800, 500),
    ], ['Accept' => 'application/json'])->assertOk()->json('data');
    $verification = test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/verification')->assertOk()->json('data');

    expect([$read['seatsOnLicence'], $read['seatsOffered']])->toBe([4, 3])
        ->and([$verification['seatsOnLicence'], $verification['seatsOffered']])->toBe([4, 3]);

    approveApplicant(approvedSeats: 4);
    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();
    $seats = fn (int $total) => test()->flushHeaders()->withToken($token)->patchJson("/api/v1/driver/commutes/{$commuteId}/seats", ['seatsTotal' => $total, 'scope' => 'all_future_days']);

    $seats(4)->assertOk();
    $seats(5)->assertStatus(422)->assertJsonPath('error.code', 'COMMUTE_SEATS_EXCEED_APPROVED');
});

it('shows the reviewer what was read and what he corrected, only with document access', function () {
    papersRead(fn (string $kind): PaperRead => $kind === 'car_licence'
        ? carLicence()
        : new PaperRead(expiresOn: '2031-05-01', confidence: 91));
    $token = applicant();
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    uploadCarPaper($token, 'registration', ['declaredPlate' => 'ن ص ر 7777'])->assertStatus(201);
    test()->flushHeaders()->withToken($token)->post('/api/v1/account/verifications/driving_licence/documents', [
        'kind' => 'licence_front', 'file' => UploadedFile::fake()->image('front.jpg', 1000, 700), 'declaredExpiresOn' => '2031-05-09',
    ], ['Accept' => 'application/json'])->assertStatus(201);
    DriverProfile::query()->sole()->forceFill(['status' => DriverProfileStatus::Draft->value])->save();
    test()->flushHeaders()->withToken($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(VerificationQueue::class)->assertSee('2031-05-01')->assertSee('2031-05-09');
    Livewire::test(DriverApplications::class)->assertSee('ن ص ر 1234')->assertSee('ن ص ر 7777');

    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(VerificationQueue::class)->assertDontSee('2031-05-09');
    Livewire::test(DriverApplications::class)->assertDontSee('ن ص ر 7777');
});

it('destroys what was read when the paper is destroyed', function () {
    papersRead(fn (): PaperRead => carLicence());
    applicant();
    VehicleDocument::query()->update(['purge_after' => now()->subDay(), 'verification_status' => 'approved']);

    app(PurgeExpiredFilesAction::class)->execute();

    expect(DB::table('vehicle_documents')->whereNotNull('ocr_payload')->count())->toBe(0);
});

it('limits how many papers one driver can have read in an hour', function () {
    config(['rafeeq.verification.document_reads_per_hour' => 1, 'rafeeq.rate_limits_enabled' => true]);
    $token = readyDriverApplicant();
    $read = fn () => test()->flushHeaders()->withToken($token)->post('/api/v1/driver/documents/read', [
        'kind' => 'national_id', 'side' => 'front', 'image' => UploadedFile::fake()->image('id.jpg', 800, 500),
    ], ['Accept' => 'application/json']);

    $read()->assertOk();
    $read()->assertStatus(429);
});

it('shows a queue of applications with two cars, and refuses a plate too long to store', function () {
    applicant();
    Vehicle::factory()->create(['driver_profile_id' => DriverProfile::query()->sole()->user_id, 'is_active' => false]);
    $vehicle = Vehicle::query()->where('is_active', true)->sole();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(DriverApplications::class)
        ->assertOk()
        ->set("cars.{$vehicle->id}.plate", str_repeat('A', 21))
        ->call('approve', $vehicle->driver_profile_id)
        ->assertHasErrors("cars.{$vehicle->id}.plate");

    expect(DriverProfile::query()->sole()->status)->toBe(DriverProfileStatus::PendingReview);
});
