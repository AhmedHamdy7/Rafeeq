<?php

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteRuleKey;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteRule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Actions\ReviewDriverApplicationAction;
use App\Domains\Driver\Actions\ReviewVehicleAction;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleTier;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
});

function setupAs(string $token)
{
    return test()->flushHeaders()->withToken($token);
}

function draftWithRoute(string $token, string $vehicleId): string
{
    $id = createCommute($token, $vehicleId)->assertStatus(201)->json('data.id');
    saveRoute($token, $id)->assertOk();

    return $id;
}

it('creates the going trip and its linked return in one call', function () {
    $token = approvedDriver();
    $going = draftWithRoute($token, Vehicle::sole()->id);

    $data = setupAs($token)->patchJson("/api/v1/commutes/{$going}", [
        'daysMask' => DaysMask::fromDays([DaysMask::SUNDAY, DaysMask::TUESDAY, DaysMask::THURSDAY])->value,
        'going' => ['arriveByLocal' => '08:00', 'perDay' => ['thu' => '09:00']],
        'return' => ['enabled' => true, 'leaveAtLocal' => '17:10'],
        'seats' => 3,
    ])->assertOk()->json('data');

    $return = CommuteOffer::query()->where('return_of_commute_id', $going)->sole();

    expect(setupAs($token)->getJson("/api/v1/commutes/{$going}")->assertOk()->json('data.seatsMax'))
        ->toBe((int) Vehicle::sole()->approved_seats);

    expect($data['schedule']['daysMask'])->toBe(42)
        ->and($data['seatsMax'])->toBe(3)
        ->and($data['returnCommute']['id'])->toBe($return->id)
        ->and($return->direction)->toBe(CommuteDirection::Return)
        ->and($return->schedule()->value('days_mask'))->toBe(42)
        ->and($return->weekdaySchedules()->pluck('promised_departure_time')->unique()->values()->all())->toBe(['17:10:00'])
        ->and(collect($data['weekdays'])->firstWhere('weekdayBit', DaysMask::THURSDAY)['promisedArrivalTime'] ?? null)->toStartWith('09:00');
});

it('changes nothing when part of the setup is refused', function () {
    $token = approvedDriver();
    $going = createCommute($token, Vehicle::sole()->id)->assertStatus(201)->json('data.id');

    setupAs($token)->patchJson("/api/v1/commutes/{$going}", [
        'daysMask' => 42,
        'going' => ['arriveByLocal' => '08:00'],
        'return' => ['enabled' => true, 'leaveAtLocal' => '17:10'],
    ])->assertStatus(422)->assertJsonPath('error.code', 'COMMUTE_INCOMPLETE');

    expect(CommuteOffer::query()->whereKey($going)->sole()->schedule()->exists())->toBeFalse()
        ->and(CommuteOffer::query()->where('return_of_commute_id', $going)->exists())->toBeFalse();
});

it('turns the way back off on the draft', function () {
    $token = approvedDriver();
    $going = draftWithRoute($token, Vehicle::sole()->id);

    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 42, 'going' => ['arriveByLocal' => '08:00'], 'return' => ['enabled' => true, 'leaveAtLocal' => '17:10']])->assertOk();
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['return' => ['enabled' => false]])->assertOk()->assertJsonPath('data.returnCommute', null);
});

it('lists the first three trips, tomorrow included, with no notice before the first', function () {
    test()->travelTo(CarbonImmutable::parse('2026-10-17 10:00', 'Africa/Cairo'));

    $token = approvedDriver();
    $going = draftWithRoute($token, Vehicle::sole()->id);

    $data = setupAs($token)->patchJson("/api/v1/commutes/{$going}", [
        'daysMask' => DaysMask::fromDays([DaysMask::SUNDAY, DaysMask::TUESDAY, DaysMask::THURSDAY])->value,
        'going' => ['arriveByLocal' => '08:00'],
    ])->assertOk()->json('data');

    expect($data['firstTripSkipped'])->toBeNull()
        ->and($data['firstTrips'])->toBe(['2026-10-18', '2026-10-20', '2026-10-22']);
});

it('publishes both directions with one call', function () {
    $token = approvedDriver();
    $going = draftWithRoute($token, Vehicle::sole()->id);
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 62, 'going' => ['arriveByLocal' => '08:00'], 'return' => ['enabled' => true, 'leaveAtLocal' => '17:10']])->assertOk();

    setupAs($token)->postJson("/api/v1/commutes/{$going}/publish")->assertOk()->assertJsonPath('data.status', 'ACTIVE');

    $return = CommuteOffer::query()->where('return_of_commute_id', $going)->sole();

    expect($return->status)->toBe(CommuteOfferStatus::Active)
        ->and(ScheduledTrip::query()->where('commute_offer_id', $return->id)->exists())->toBeTrue();
});

it('publishes neither direction when the way back cannot go live', function () {
    $token = approvedDriver();
    $going = draftWithRoute($token, Vehicle::sole()->id);
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 62, 'going' => ['arriveByLocal' => '08:00'], 'return' => ['enabled' => true, 'leaveAtLocal' => '07:30']])->assertOk();

    setupAs($token)->postJson("/api/v1/commutes/{$going}/publish")->assertStatus(409)->assertJsonPath('error.code', 'COMMUTE_SCHEDULE_OVERLAP');

    expect(CommuteOffer::query()->findOrFail($going)->status)->toBe(CommuteOfferStatus::Draft)
        ->and(CommuteOffer::query()->where('return_of_commute_id', $going)->sole()->status)->toBe(CommuteOfferStatus::Draft)
        ->and(ScheduledTrip::query()->count())->toBe(0);
});

it('waits for verification, then goes live by itself on driver_verified', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    setupAs($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    $going = draftWithRoute($token, Vehicle::sole()->id);
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 62, 'going' => ['arriveByLocal' => '08:00'], 'return' => ['enabled' => true, 'leaveAtLocal' => '17:10']])->assertOk();

    setupAs($token)->postJson("/api/v1/commutes/{$going}/publish")->assertOk()->assertJsonPath('data.status', 'AWAITING_VERIFICATION');

    $return = CommuteOffer::query()->where('return_of_commute_id', $going)->sole();

    expect($return->status)->toBe(CommuteOfferStatus::AwaitingVerification)
        ->and(ScheduledTrip::query()->count())->toBe(0);

    $profile = DriverProfile::query()->where('status', DriverProfileStatus::PendingReview->value)->sole();
    $reviewer = AdminUser::factory()->create();

    foreach ($profile->vehicles()->get() as $vehicle) {
        app(ReviewVehicleAction::class)->execute($vehicle, $reviewer, 3, VehicleTier::Standard, true);
    }

    app(ReviewDriverApplicationAction::class)->approve($profile->refresh(), $reviewer);

    expect(CommuteOffer::query()->findOrFail($going)->status)->toBe(CommuteOfferStatus::Active)
        ->and($return->refresh()->status)->toBe(CommuteOfferStatus::Active)
        ->and(ScheduledTrip::query()->where('commute_offer_id', $going)->exists())->toBeTrue();
});

it('gives a trip saved before the car the approved car on verification, seats capped, and opens it', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    setupAs($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    $going = setupAs($token)->postJson('/api/v1/commutes', [])->assertStatus(201)->json('data.id');
    saveRoute($token, $going)->assertOk();
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 62, 'seatsTotal' => 5, 'going' => ['arriveByLocal' => '08:00']])->assertOk();
    CommuteOffer::query()->whereKey($going)->update(['vehicle_id' => null]);
    setupAs($token)->postJson("/api/v1/commutes/{$going}/publish")->assertOk()->assertJsonPath('data.status', 'AWAITING_VERIFICATION');

    expect(CommuteOffer::query()->findOrFail($going)->vehicle_id)->toBeNull();

    $profile = DriverProfile::query()->where('status', DriverProfileStatus::PendingReview->value)->sole();
    $reviewer = AdminUser::factory()->create();

    foreach ($profile->vehicles()->get() as $vehicle) {
        app(ReviewVehicleAction::class)->execute($vehicle, $reviewer, 3, VehicleTier::Standard, true);
    }

    app(ReviewDriverApplicationAction::class)->approve($profile->refresh(), $reviewer);

    $offer = CommuteOffer::query()->findOrFail($going);

    expect($offer->status)->toBe(CommuteOfferStatus::Active)
        ->and($offer->vehicle_id)->toBe(Vehicle::sole()->id)
        ->and($offer->seats_total)->toBe(3)
        ->and(ScheduledTrip::query()->where('commute_offer_id', $going)->exists())->toBeTrue();
});

it('turns AC off on a trip saved before a car with no AC, and opens it on verification', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    setupAs($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    $going = setupAs($token)->postJson('/api/v1/commutes', [])->assertStatus(201)->json('data.id');
    saveRoute($token, $going)->assertOk();
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 62, 'seatsTotal' => 3, 'going' => ['arriveByLocal' => '08:00']])->assertOk();
    CommuteOffer::query()->whereKey($going)->update(['vehicle_id' => null]);
    CommuteRule::query()->updateOrCreate(['commute_offer_id' => $going, 'rule_key' => CommuteRuleKey::Ac->value], ['rule_value' => true]);
    setupAs($token)->postJson("/api/v1/commutes/{$going}/publish")->assertOk()->assertJsonPath('data.status', 'AWAITING_VERIFICATION');

    $profile = DriverProfile::query()->where('status', DriverProfileStatus::PendingReview->value)->sole();
    $reviewer = AdminUser::factory()->create();

    foreach ($profile->vehicles()->get() as $vehicle) {
        app(ReviewVehicleAction::class)->execute($vehicle, $reviewer, 3, VehicleTier::Standard, false);
    }

    app(ReviewDriverApplicationAction::class)->approve($profile->refresh(), $reviewer);

    $offer = CommuteOffer::query()->findOrFail($going);

    expect($offer->status)->toBe(CommuteOfferStatus::Active)
        ->and($offer->vehicle_id)->toBe(Vehicle::sole()->id)
        ->and($offer->runsAc())->toBeFalse()
        ->and($offer->rules()->where('rule_key', CommuteRuleKey::Ac->value)->where('rule_value', true)->exists())->toBeFalse();
});

it('makes the way back of a trip saved before the car wait for verification too, and opens both', function () {
    $token = readyDriverApplicant();
    completeDriverApplication($token);
    setupAs($token)->postJson('/api/v1/driver/application/submit')->assertOk();

    $going = setupAs($token)->postJson('/api/v1/commutes', [])->assertStatus(201)->json('data.id');
    saveRoute($token, $going)->assertOk();
    setupAs($token)->patchJson("/api/v1/commutes/{$going}", ['daysMask' => 62, 'seatsTotal' => 3, 'going' => ['arriveByLocal' => '08:00'], 'return' => ['enabled' => true, 'leaveAtLocal' => '17:10']])->assertOk();
    CommuteOffer::query()->whereKey($going)->update(['vehicle_id' => null]);
    CommuteOffer::query()->where('return_of_commute_id', $going)->update(['vehicle_id' => null]);

    setupAs($token)->postJson("/api/v1/commutes/{$going}/publish")->assertOk()->assertJsonPath('data.status', 'AWAITING_VERIFICATION');

    $return = CommuteOffer::query()->where('return_of_commute_id', $going)->sole();

    expect($return->status)->toBe(CommuteOfferStatus::AwaitingVerification);

    $profile = DriverProfile::query()->where('status', DriverProfileStatus::PendingReview->value)->sole();
    $reviewer = AdminUser::factory()->create();

    foreach ($profile->vehicles()->get() as $vehicle) {
        app(ReviewVehicleAction::class)->execute($vehicle, $reviewer, 3, VehicleTier::Standard, true);
    }

    app(ReviewDriverApplicationAction::class)->approve($profile->refresh(), $reviewer);

    expect(CommuteOffer::query()->findOrFail($going)->status)->toBe(CommuteOfferStatus::Active)
        ->and($return->refresh()->status)->toBe(CommuteOfferStatus::Active);
});

it('has no separate call for the way back any more', function () {
    $token = approvedDriver();
    $going = draftWithRoute($token, Vehicle::sole()->id);

    setupAs($token)->postJson("/api/v1/commutes/{$going}/return")->assertNotFound();
});
