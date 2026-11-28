<?php

use App\Domains\Admin\Actions\ManageDebtAction;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Commute\Actions\ChangeCommuteStatusAction;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\CommuteOperationReason;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Support\DemandMatchCount;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtPayment;
use App\Domains\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")
        ->assertOk()
        ->assertJsonPath('data.status', 'ACTIVE')
        ->assertJsonPath('data.intake', 'OPEN')
        ->assertJsonPath('data.operation', 'RUNNING')
        ->assertJsonPath('data.operationReason', null)
        ->assertJsonPath('data.pausedFrom', null);

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->value('id');
    $this->paxToken = verifiedPassenger('01112223344');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
});

function setCommuteState(string $commuteId, array $state): void
{
    CommuteOffer::query()->whereKey($commuteId)->update($state);
}

it('refuses a new request while intake is paused for the fee', function () {
    setCommuteState($this->commuteId, ['intake' => CommuteIntake::PausedForFee->value]);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'COMMUTE_NOT_TAKING_REQUESTS');
});

it('refuses a new request while a pause is scheduled', function () {
    setCommuteState($this->commuteId, ['intake' => CommuteIntake::PausedForPause->value, 'paused_from' => now()->addDays(5)->toDateString()]);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'COMMUTE_NOT_TAKING_REQUESTS');
});

it('hides a trip whose drives do not happen from a new request, as from search', function (string $operation) {
    setCommuteState($this->commuteId, ['operation' => $operation, 'operation_reason' => $operation === 'stopped' ? 'licence_expired' : null]);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])
        ->assertStatus(404);
})->with(['paused', 'stopped']);

it('counts only trips taking requests in demand matching', function () {
    $offer = CommuteOffer::query()->findOrFail($this->commuteId);

    expect(CommuteOffer::query()->takingRequests()->whereKey($offer->id)->exists())->toBeTrue();

    setCommuteState($this->commuteId, ['intake' => CommuteIntake::PausedForFee->value]);

    expect(CommuteOffer::query()->takingRequests()->whereKey($offer->id)->exists())->toBeFalse()
        ->and(CommuteOffer::query()->driving()->whereKey($offer->id)->exists())->toBeTrue()
        ->and(DemandMatchCount::for([]))->toBe([]);
});

it('pauses by the driver as operation paused from today, then resumes to running', function () {
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/pause")
        ->assertOk()
        ->assertJsonPath('data.status', 'ACTIVE')
        ->assertJsonPath('data.operation', 'PAUSED')
        ->assertJsonPath('data.operationReason', null)
        ->assertJsonPath('data.pausedFrom', now('Africa/Cairo')->toDateString());

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/pause")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'COMMUTE_INVALID_TRANSITION');

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/resume")
        ->assertOk()
        ->assertJsonPath('data.operation', 'RUNNING')
        ->assertJsonPath('data.intake', 'OPEN')
        ->assertJsonPath('data.pausedFrom', null);
});

it('stops a trip with a reason, which only the matching path lifts', function (CommuteOperationReason $reason) {
    $offer = app(ChangeCommuteStatusAction::class)->stop(CommuteOffer::query()->findOrFail($this->commuteId), $reason);

    expect($offer->status)->toBe(CommuteOfferStatus::Active)
        ->and($offer->operation)->toBe(CommuteOperation::Stopped)
        ->and($offer->operation_reason)->toBe($reason)
        ->and($offer->intake)->toBe($reason === CommuteOperationReason::DebtUnpaid ? CommuteIntake::PausedForFee : CommuteIntake::Open);
})->with(CommuteOperationReason::cases());

it('sets intake open again once the overdue fee is paid', function () {
    owe($this->driver->id, 1_800, weeksAgo: 2);
    test()->artisan('payments:sweep-debts')->assertSuccessful();

    expect(CommuteOffer::query()->findOrFail($this->commuteId)->intake)->toBe(CommuteIntake::PausedForFee);

    $payment = DebtPayment::factory()->create(['user_id' => $this->driver->id, 'side' => DebtSide::Driver, 'amount_piastres' => 1_800]);
    app(ManageDebtAction::class)->confirmPayment($payment, AdminUser::factory()->create());

    $offer = CommuteOffer::query()->findOrFail($this->commuteId);

    expect($offer->intake)->toBe(CommuteIntake::Open)
        ->and($offer->operation)->toBe(CommuteOperation::Stopped)
        ->and($offer->operation_reason)->toBe(CommuteOperationReason::DebtUnpaid);
});

it('keeps each state machine closed', function () {
    expect(CommuteIntake::Open->canTransitionTo(CommuteIntake::PausedForFee))->toBeTrue()
        ->and(CommuteIntake::PausedForFee->canTransitionTo(CommuteIntake::Open))->toBeTrue()
        ->and(CommuteOperation::Running->canTransitionTo(CommuteOperation::Paused))->toBeTrue()
        ->and(CommuteOperation::Stopped->canTransitionTo(CommuteOperation::Paused))->toBeFalse()
        ->and(CommuteOperation::Paused->canTransitionTo(CommuteOperation::Paused))->toBeFalse();
});

it('refuses to stop a draft', function () {
    $draft = CommuteOffer::factory()->create();

    expect(fn () => app(ChangeCommuteStatusAction::class)->stop($draft, CommuteOperationReason::ByStaff))
        ->toThrow(DomainException::class);
});
