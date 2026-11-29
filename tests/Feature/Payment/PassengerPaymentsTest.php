<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Actions\SettleBookingAction;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Enums\WarningFeeStatus;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\MemberWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);
    test()->travelTo(CarbonImmutable::parse('2026-10-14 10:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->paxToken = verifiedPassenger('01112229999', device: 'pax-weekly');
    $this->pax = User::query()->where('phone_e164', '+201112229999')->sole();

    $requestId = requestSeat($this->paxToken, $this->commuteId, [
        'commitment' => 'every_week',
        'requestedDaysMask' => DaysMask::weekdaysSunToThu()->value,
    ])->assertStatus(201)->json('data.id');

    test()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/approve")->assertStatus(201);
    passUndoWindow();

    $this->booking = fn (string $date): Booking => Booking::query()
        ->where('passenger_user_id', $this->pax->id)
        ->where('scheduled_trip_id', ScheduledTrip::query()->where('trip_date', $date)->sole()->id)
        ->sole();
});

function droppedOff(string $driverToken, Booking $booking): void
{
    $tripId = $booking->scheduled_trip_id;

    underway($driverToken, $tripId);
    checkIn($driverToken, $tripId, ['bookingId' => $booking->id])->assertOk();
    test()->withToken($driverToken)->postJson("/api/v1/trips/{$tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    test()->withToken($driverToken)->postJson("/api/v1/trips/{$tripId}/drop-off", ['bookingId' => $booking->id])->assertOk();
    test()->withToken($driverToken)->postJson("/api/v1/trips/{$tripId}/complete")->assertOk();
}

it('tells her what is owed, on which ride, and lists this month by ride, fee and unpaid ride', function () {
    $unpaid = ($this->booking)('2026-10-15');
    $paid = ($this->booking)('2026-10-18');
    $next = ($this->booking)('2026-10-19');

    app(SettleBookingAction::class)->execute($paid);
    $paid->forceFill(['status' => BookingStatus::Completed->value, 'cash_status' => 'paid'])->save();

    droppedOff($this->driverToken, $unpaid);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/bookings/{$unpaid->id}/unpaid-report")->assertCreated();

    $cancelled = ($this->booking)('2026-10-20');
    $fee = MemberWarning::factory()->feeEligible()->create([
        'user_id' => $this->pax->id,
        'kind' => WarningKind::LateCancel,
        'booking_id' => $cancelled->id,
        'fee_piastres' => 1_000,
        'occurred_on' => '2026-10-14',
        'delivered_at' => now(),
    ]);
    $line = DebtLedger::charge($this->pax, DebtEntryType::Fee, 1_000, 'late_cancel', $cancelled, side: DebtSide::Passenger);
    $fee->forceFill(['debt_entry_id' => $line->id])->save();

    MemberWarning::factory()->feeEligible()->create([
        'user_id' => $this->pax->id,
        'kind' => WarningKind::NoShow,
        'booking_id' => ($this->booking)('2026-10-21')->id,
        'fee_piastres' => 2_000,
        'fee_status' => WarningFeeStatus::Waived,
        'occurred_on' => '2026-10-13',
    ]);

    setPlatformSetting('debt.passenger_suspension_days', 10);

    $passenger = test()->flushHeaders()->withToken($this->paxToken)->getJson('/api/v1/account/debt')->assertOk()->json('data.passenger');
    $price = (int) $unpaid->price_snapshot_piastres;
    $byKind = collect($passenger['thisMonth'])->keyBy('kind');

    expect($passenger['owedNowPiastres'])->toBe(1_000 + $price)
        ->and($passenger['owedOn'])->toBe(['bookingId' => $next->id, 'date' => '2026-10-19'])
        ->and($passenger['limits'])->toBe(['maxDays' => 10, 'maxPiastres' => 20_000])
        ->and($passenger['week'])->toBeNull()
        ->and($passenger['thisMonth'])->toHaveCount(4)
        ->and($byKind['ride'])->toMatchArray([
            'date' => '2026-10-18',
            'bookingId' => $paid->id,
            'driverFirstName' => User::query()->where('phone_e164', '+201012345678')->value('public_first_name'),
            'commitment' => 'every_week',
            'amountPiastres' => (int) $paid->price_snapshot_piastres,
            'status' => 'paid_cash',
            'disputeBy' => null,
        ])
        ->and($byKind['ride']['routeLabel'])->toContain('→')
        ->and($byKind['unpaid_ride'])->toMatchArray([
            'date' => '2026-10-14',
            'bookingId' => $unpaid->id,
            'amountPiastres' => $price,
            'status' => 'disputable',
            'disputeBy' => $next->scheduledTrip->departure_at->utc()->toIso8601String(),
        ])
        ->and($byKind['late_cancel'])->toMatchArray([
            'date' => '2026-10-14',
            'amountPiastres' => 1_000,
            'status' => 'disputable',
        ])
        ->and($byKind['late_cancel']['disputeBy'])->not->toBeNull()
        ->and($byKind['no_show'])->toMatchArray(['amountPiastres' => 2_000, 'status' => 'dropped', 'disputeBy' => null])
        ->and(array_column($passenger['thisMonth'], 'date'))->toBe(['2026-10-18', '2026-10-14', '2026-10-14', '2026-10-13']);

    $this->travel(3)->days();

    $later = collect(test()->flushHeaders()->withToken($this->paxToken)->getJson('/api/v1/account/debt')->assertOk()->json('data.passenger.thisMonth'))->keyBy('kind');

    expect($later['late_cancel']['status'])->toBe('added_to_next');
});

it('leaves out the passenger fields on the driver side', function () {
    $driver = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/account/debt')->assertOk()->json('data.driver');

    expect($driver['owedOn'])->toBeNull()
        ->and($driver['thisMonth'])->toBeNull()
        ->and($driver['limits'])->toBeNull();
});
