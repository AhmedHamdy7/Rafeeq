<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Payment\Actions\MoveDueUnpaidRidesAction;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Support\TripPlan;
use App\Livewire\Admin\Payments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60, 'rafeeq.testing.api' => true]);
    test()->travelTo(CarbonImmutable::parse('2026-10-14 10:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->paxToken = verifiedPassenger('01112223344');
    $this->firstTrip = ScheduledTrip::query()->where('trip_date', '2026-10-15')->sole();
    $this->nextTrip = ScheduledTrip::query()->where('trip_date', '2026-10-18')->sole();

    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, [
        'scheduledTripId' => $this->firstTrip->id,
    ])->assertStatus(201)->json('data.id'));
});

function rideAndDropOff(string $driverToken, string $tripId, string $bookingId): void
{
    underway($driverToken, $tripId);
    checkIn($driverToken, $tripId, ['bookingId' => $bookingId])->assertOk();
    test()->withToken($driverToken)->postJson("/api/v1/trips/{$tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    test()->withToken($driverToken)->postJson("/api/v1/trips/{$tripId}/drop-off", ['bookingId' => $bookingId])->assertOk();
    test()->withToken($driverToken)->postJson("/api/v1/trips/{$tripId}/complete")->assertOk();
}

function moneyPushes(NotificationType $type): array
{
    return OutboxEvent::query()->get()
        ->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === $type->value)
        ->values()
        ->all();
}

function weeklyRider(object $test): void
{
    $token = verifiedPassenger('01112229999', device: 'pax-weekly');
    $requestId = requestSeat($token, $test->commuteId, [
        'commitment' => 'every_week',
        'requestedDaysMask' => DaysMask::weekdaysSunToThu()->value,
    ])->assertStatus(201)->json('data.id');

    test()->withToken($test->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/approve")->assertStatus(201);
    passUndoWindow();

    $test->paxToken = $token;
    $test->bookingId = Booking::query()->where('scheduled_trip_id', $test->firstTrip->id)->whereHas('passenger', fn ($q) => $q->where('phone_e164', '+201112229999'))->sole()->id;
    $test->nextBookingId = Booking::query()->where('scheduled_trip_id', $test->nextTrip->id)->whereHas('passenger', fn ($q) => $q->where('phone_e164', '+201112229999'))->sole()->id;
}

it('ticks cash idempotently and sums the drive', function () {
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $price = (int) Booking::query()->find($this->bookingId)->price_snapshot_piastres;

    $summary = test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->firstTrip->id}/cash", ['bookingId' => $this->bookingId, 'paid' => true])
        ->assertOk()->json('data');

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->firstTrip->id}/cash", ['bookingId' => $this->bookingId, 'paid' => true])
        ->assertOk();

    expect($summary['collectedPiastres'])->toBe($price)
        ->and($summary['expectedPiastres'])->toBe($price)
        ->and($summary['riders'][0]['cashStatus'])->toBe('paid')
        ->and($summary)->toHaveKeys(['keepPiastres', 'feePiastres', 'next'])
        ->and(Booking::query()->find($this->bookingId)->cash_status->value)->toBe('paid');

    test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'UNPAID_REPORT_NOT_ALLOWED');
});

it('puts an unpaid ride on her next ride with that driver, never in the fee line, and once', function () {
    weeklyRider($this);
    $nextBooking = $this->nextBookingId;
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $price = (int) Booking::query()->find($this->bookingId)->price_snapshot_piastres;
    $commissionLines = DebtEntry::query()->where('type', DebtEntryType::Commission->value)->count();

    $ride = test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")
        ->assertCreated()->json('data');

    test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")
        ->assertStatus(409);

    $next = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$nextBooking}")->assertOk()->json('data');

    expect($ride['settleBookingId'])->toBe($nextBooking)
        ->and($next['owedRidesPiastres'])->toBe($price)
        ->and($next['feeLinePiastres'])->toBe(0)
        ->and($next['amountToPayPiastres'])->toBe($next['price']['totalPiastres'] + $price)
        ->and(Booking::query()->find($this->bookingId)->cash_status->value)->toBe('unpaid')
        ->and(moneyPushes(NotificationType::UnpaidReported))->toHaveCount(1)
        ->and(DebtEntry::query()->where('type', DebtEntryType::Commission->value)->count())->toBe($commissionLines);

    $plan = test()->withToken($this->driverToken)->getJson("/api/v1/driver/trips/{$this->nextTrip->id}/plan")->assertOk()->json('data');
    $rider = collect($plan['stops'])->flatMap(fn (array $stop): array => $stop['riders'])->firstWhere('bookingId', $nextBooking);

    expect($rider['owedPiastres'])->toBe($price)
        ->and($rider['owedFromDate'])->toBe(ScheduledTrip::query()->find($this->firstTrip->id)->trip_date->toDateString())
        ->and($plan['collectPiastres'])->toBe($next['price']['totalPiastres'] + $price);
});

it('refuses a report after the window', function () {
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    test()->travel(25)->hours();

    test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")
        ->assertStatus(409)
        ->assertJsonPath('error.fields.reason.0', 'window_closed');
});

it('holds the entry while staff check her “I paid”, and an upheld report puts it back', function () {
    weeklyRider($this);
    $nextBooking = $this->nextBookingId;
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $rideId = test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")->assertCreated()->json('data.id');

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/account/debt/entries/{$rideId}/appeal", ['reason' => 'I paid him in cash at the gate.'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'ON_HOLD');

    expect(Booking::query()->find($nextBooking)->owed_rides_piastres)->toBe(0);

    test()->withToken($this->paxToken)->postJson("/api/v1/testing/debt/entries/{$rideId}/appeal/decide", ['decision' => 'upheld'])->assertOk();

    expect(Booking::query()->find($nextBooking)->owed_rides_piastres)->toBeGreaterThan(0)
        ->and(moneyPushes(NotificationType::UnpaidDisputeDecided))->toHaveCount(1)
        ->and(ReliabilityEvent::query()->where('kind', ReliabilityEventKind::DriverFalseUnpaidReport->value)->count())->toBe(0);
});

it('removes an overturned report and puts it on the driver’s record with the payment-lie fee', function () {
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $rideId = test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")->assertCreated()->json('data.id');

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/account/debt/entries/{$rideId}/appeal", ['reason' => 'I paid him in cash at the gate.'])
        ->assertCreated();

    test()->withToken($this->paxToken)->postJson("/api/v1/testing/debt/entries/{$rideId}/appeal/decide", ['decision' => 'overturned'])->assertOk();

    expect(UnpaidRide::query()->find($rideId)->status->value)->toBe('overturned')
        ->and(ReliabilityEvent::query()->where('kind', ReliabilityEventKind::DriverFalseUnpaidReport->value)->count())->toBe(1)
        ->and(DebtEntry::query()->where('idempotency_key', "payment_lie:{$this->bookingId}")->exists())->toBeTrue()
        ->and(moneyPushes(NotificationType::UnpaidDisputeDecided)[0]->payload['wording'])->toBe('unpaid_dispute_decided_overturned');
});

it('moves an unpaid ride with no next ride in 14 days to a debt to YuGo, credited to the driver', function () {
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $rideId = test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")->assertCreated()->json('data.id');
    $price = (int) Booking::query()->find($this->bookingId)->price_snapshot_piastres;
    $passengerId = (string) Booking::query()->find($this->bookingId)->passenger_user_id;
    $driverBefore = DebtLedger::balanceOf((string) Booking::query()->find($this->bookingId)->driver_profile_id, DebtSide::Driver);

    test()->travel(13)->days();
    app(MoveDueUnpaidRidesAction::class)->execute();
    expect(UnpaidRide::query()->find($rideId)->status->value)->toBe('open');

    test()->travel(2)->days();
    app(MoveDueUnpaidRidesAction::class)->execute();
    app(MoveDueUnpaidRidesAction::class)->execute();

    expect(UnpaidRide::query()->find($rideId)->status->value)->toBe('moved_to_debt')
        ->and((int) DebtEntry::query()->where('type', DebtEntryType::UnpaidRide->value)->where('user_id', $passengerId)->sum('amount_piastres'))->toBe($price)
        ->and(DebtLedger::balanceOf((string) Booking::query()->find($this->bookingId)->driver_profile_id, DebtSide::Driver))->toBe($driverBefore - $price);
});

it('settles the owed ride when the driver ticks her next ride paid', function () {
    weeklyRider($this);
    $nextBooking = $this->nextBookingId;
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $rideId = test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")->assertCreated()->json('data.id');

    test()->travelTo(CarbonImmutable::instance($this->nextTrip->departure_at)->subMinutes(10));
    rideAndDropOff($this->driverToken, $this->nextTrip->id, $nextBooking);

    $summary = test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->nextTrip->id}/cash", ['bookingId' => $nextBooking, 'paid' => true])
        ->assertOk()->json('data');

    expect(UnpaidRide::query()->find($rideId)->status->value)->toBe('collected')
        ->and($summary['riders'][0]['owedFromDate'])->toBe(ScheduledTrip::query()->find($this->firstTrip->id)->trip_date->toDateString())
        ->and($summary['collectedPiastres'])->toBe(TripPlanAmount::of($nextBooking));
});

final class TripPlanAmount
{
    public static function of(string $bookingId): int
    {
        return TripPlan::amountToPay(Booking::query()->findOrFail($bookingId));
    }
}

it('lets finance decide an “I paid” on the dashboard', function () {
    rideAndDropOff($this->driverToken, $this->firstTrip->id, $this->bookingId);
    $rideId = test()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$this->bookingId}/unpaid-report")->assertCreated()->json('data.id');
    test()->withToken($this->paxToken)
        ->postJson("/api/v1/account/debt/entries/{$rideId}/appeal", ['reason' => 'I paid him in cash at the gate.'])
        ->assertCreated();

    actingAsAdmin(adminWithRole(AdminRole::Finance));

    Livewire::test(Payments::class)
        ->assertSee('I paid him in cash at the gate.')
        ->call('decideUnpaid', $rideId, true)
        ->assertHasNoErrors()
        ->assertDontSee('I paid him in cash at the gate.');

    expect(UnpaidRide::query()->find($rideId)->status->value)->toBe('overturned');
});
