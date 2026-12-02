<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Enums\PhotoStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\MemberWarning;
use App\Livewire\Admin\ProfilePhotos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = passenger('01112223344');
    $this->user = User::query()->where('phone_e164', '+201112223344')->sole();
});

function uploadPhoto(string $token): TestResponse
{
    return test()->flushHeaders()->withToken($token)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('me.jpg', 600, 800)], ['Accept' => 'application/json']);
}

it('gives the profile screen everything in one payload (P-36)', function () {
    setUserStat($this->user->id, ['completed_trips_as_passenger' => 12, 'avg_rating_as_passenger' => 4.9, 'rating_count_as_passenger' => 7, 'on_time_rate' => 96]);
    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/me/places', ['kind' => 'home', 'lat' => 30.06, 'lng' => 31.49, 'areaLabel' => 'New Cairo'])->assertCreated();
    CommuteDemand::factory()->create(['passenger_user_id' => $this->user->id]);
    MemberWarning::factory()->create(['user_id' => $this->user->id, 'kind' => WarningKind::LateCancel, 'delivered_at' => now()]);

    $data = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/account/stats')->assertOk()->json('data');

    expect($data)->toMatchArray([
        'ridesCount' => 12,
        'rating' => 4.9,
        'onTimeRate' => 96.0,
        'areaLabel' => 'New Cairo',
        'warningsCount' => 1,
        'ratingsCount' => 7,
        'owedPiastres' => 0,
        'watchingCount' => 1,
        'photo' => null,
    ])->and($data)->toHaveKey('ridingSince');
});

it('answers 304 on the profile until something on it changes', function () {
    $etag = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/account/stats')->assertOk()->headers->get('ETag');

    test()->flushHeaders()->withToken($this->token)->withHeaders(['If-None-Match' => $etag])->getJson('/api/v1/account/stats')->assertStatus(304);

    MemberWarning::factory()->create(['user_id' => $this->user->id, 'kind' => WarningKind::LateCancel, 'delivered_at' => now()]);

    test()->flushHeaders()->withToken($this->token)->withHeaders(['If-None-Match' => $etag])->getJson('/api/v1/account/stats')->assertOk();
});

it('takes a photo, keeps it pending until checked, and shows it to a driver only once approved (P-37, D-34)', function () {
    uploadPhoto($this->token)->assertCreated()->assertJsonPath('data.state', 'pending');

    expect($this->user->fresh()->photo_status)->toBe(PhotoStatus::Pending);
    test()->flushHeaders()->withToken($this->token)->get('/api/v1/account/photo')->assertOk();
    test()->flushHeaders()->withToken(passenger('01112229999', device: 'pax-2'))->getJson("/api/v1/users/{$this->user->id}/avatar")->assertNotFound();

    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(ProfilePhotos::class)
        ->assertSee($this->user->full_name)
        ->call('approve', $this->user->id)
        ->assertOk();

    expect($this->user->fresh()->photo_status)->toBe(PhotoStatus::Approved);
    test()->flushHeaders()->withToken(passenger('01112229999', device: 'pax-2'))->get("/api/v1/users/{$this->user->id}/avatar")->assertOk();

    test()->flushHeaders()->withToken($this->token)->deleteJson('/api/v1/account/photo')->assertOk();

    expect($this->user->fresh()->photo_path)->toBeNull();
});

it('lets staff reject a photo with a reason she can read', function () {
    uploadPhoto($this->token)->assertCreated();
    actingAsAdmin(adminWithRole(AdminRole::Verification));

    Livewire::test(ProfilePhotos::class)
        ->call('openRejection', $this->user->id)
        ->set('reason', 'Your face is not visible')
        ->call('reject')
        ->assertHasNoErrors();

    $photo = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/account/stats')->json('data.photo');

    expect($photo)->toMatchArray(['state' => 'rejected', 'rejectionReason' => 'Your face is not visible']);
});

it('puts an approved passenger photo on the driver\'s request card', function () {
    $this->user->forceFill(['photo_path' => 'users/x/photo.jpg', 'photo_status' => PhotoStatus::Approved])->save();
    $driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $commuteId = readyCommute($driverToken, Vehicle::sole()->id);
    SeatRequest::factory()->create(['passenger_user_id' => $this->user->id, 'commute_offer_id' => $commuteId, 'status' => SeatRequestStatus::Pending]);

    $row = test()->flushHeaders()->withToken($driverToken)->getJson('/api/v1/driver/seat-requests')->assertOk()->json('data.0');

    expect($row['rider']['photoUrl'])->toEndWith("/api/v1/users/{$this->user->id}/avatar");
});

it('shows her record with counts, recent items and the fee ladder (P-38)', function () {
    MemberWarning::factory()->create(['user_id' => $this->user->id, 'kind' => WarningKind::LateCancel, 'delivered_at' => now(), 'occurred_on' => now()->toDateString()]);
    MemberWarning::factory()->create(['user_id' => $this->user->id, 'kind' => WarningKind::NoShow, 'delivered_at' => now()->subDays(5), 'occurred_on' => now()->subDays(5)->toDateString(), 'dispute_resolution' => 'overturned']);

    $record = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/account/record')->assertOk()->json('data');

    expect(array_keys($record))->toBe(['onTimeRate', 'window', 'counts', 'recent', 'ladders'])
        ->and($record['window'])->toBe(90)
        ->and($record['counts'])->toBe(['rides' => 0, 'lateCancels' => 1, 'missedPickups' => 0, 'lateAtPickup' => 0])
        ->and(array_column($record['recent'], 'status'))->toBe(['disputable', 'removed'])
        ->and($record['recent'][0])->toHaveKeys(['hoursBefore', 'ordinal', 'driverFirstName', 'reason'])
        ->and($record['recent'][0]['ordinal'])->toBe(1)
        ->and($record['recent'][0]['reason'])->toBeNull()
        ->and($record['recent'][1]['reason'])->toBe('overturned')
        ->and(array_keys($record['ladders']))->toBe(['lateCancel', 'missedPickup', 'lateBoarding']);

    foreach ($record['ladders'] as $ladder) {
        expect(array_keys($ladder))->toBe(['priceExamplePiastres', 'steps'])
            ->and($ladder['steps'])->toHaveCount(5)
            ->and($ladder['steps'][0]['kind'])->toBe('warning');
    }
});

it('changes the phone number by a code sent to the new one (P-43)', function () {
    $sender = fakeOtpSender();
    $start = test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/account/phone/change', ['phone' => '01155556666'])->assertCreated()->json('data');

    expect($start)->toHaveKeys(['challengeId', 'expiresInSeconds', 'maskedPhone']);

    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/account/phone/verify', ['code' => $sender->lastCode()])
        ->assertOk()
        ->assertJsonPath('data.phone', '+201155556666');

    passenger('01177778888', device: 'pax-3');

    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/account/phone/change', ['phone' => '01177778888'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PHONE_TAKEN');
});

it('answers PHONE_TAKEN when someone takes the new number while the code is being checked', function () {
    $sender = fakeOtpSender();
    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/account/phone/change', ['phone' => '01155556666'])->assertCreated();

    $taken = false;
    DB::listen(function ($query) use (&$taken): void {
        if ($taken || ! str_contains($query->sql, 'from `users`') || ! str_contains(implode(',', array_map('strval', $query->bindings)), '+201155556666')) {
            return;
        }

        $taken = true;
        User::factory()->create(['phone_e164' => '+201155556666']);
    });

    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/account/phone/verify', ['code' => $sender->lastCode()])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PHONE_TAKEN');

    expect($taken)->toBeTrue();
});

it('locks gender and date of birth after sign-up and keeps no email (P-43, Q-9)', function () {
    test()->flushHeaders()->withToken($this->token)->putJson('/api/v1/account/profile/basic', ['fullName' => 'سارة أحمد', 'gender' => 'man', 'dateOfBirth' => '1995-01-01'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'FIELD_LOCKED');

    expect(Schema::hasColumn('users', 'email'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'email_verified_at'))->toBeFalse();
});
