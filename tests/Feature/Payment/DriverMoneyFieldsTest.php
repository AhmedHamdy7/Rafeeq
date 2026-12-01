<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\DebtSettings;
use App\Domains\Payment\Support\SettlementWeek;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
});

function driverFee(string $token): array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/drives')->assertOk()->json('data.fee');
}

it('splits this fee week from an overdue one on the Drives fee', function () {
    owe((string) $this->driver->id, 22_100, weeksAgo: 1);
    owe((string) $this->driver->id, 5_100);

    $fee = driverFee($this->driverToken);
    $missed = SettlementWeek::shift(SettlementWeek::current(), -1);

    expect($fee)->toMatchArray([
        'soFarPiastres' => 27_200,
        'weekSoFarPiastres' => 5_100,
        'weekFrom' => '2026-12-05',
        'weekTo' => '2026-12-11',
    ])->and($fee['overdue'])->toBe([
        'owedPiastres' => 22_100,
        'lateFeePiastres' => 0,
        'dueAt' => SettlementWeek::dueAt($missed)->utc()->toIso8601String(),
        'stopsDrivingAt' => SettlementWeek::dueAt(SettlementWeek::shift($missed, DebtSettings::weeksBeforeSuspension() - 1))->utc()->toIso8601String(),
    ]);
});

it('sends no overdue block while only this week is owed', function () {
    owe((string) $this->driver->id, 5_100);

    $fee = driverFee($this->driverToken);

    expect($fee['overdue'])->toBeNull()
        ->and($fee['weekSoFarPiastres'])->toBe(5_100)
        ->and($fee['soFarPiastres'])->toBe(5_100);
});

it('gives each statement week its first and last drive dates', function () {
    $trips = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->take(2)->get();
    $riders = [verifiedPassenger('01112223344', device: 'pax-1'), verifiedPassenger('01112223355', device: 'pax-2')];

    foreach ($trips as $index => $trip) {
        $requestId = requestSeat($riders[$index], $this->commuteId, ['scheduledTripId' => $trip->id])->assertStatus(201)->json('data.id');
        $bookingId = approveSeat($this->driverToken, $requestId);
        DebtLedger::record((string) $this->driver->id, DebtSide::Driver, DebtEntryType::Commission, 1_700, 'seat_commission', bookingId: $bookingId, weekOf: SettlementWeek::current());
    }

    $weeks = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/account/debt/statements')->assertOk()->json('data.weeks');

    expect($weeks[0])->toMatchArray([
        'drives' => 2,
        'firstDriveDate' => $trips[0]->trip_date->toDateString(),
        'lastDriveDate' => $trips[1]->trip_date->toDateString(),
    ])->and($weeks[1])->toMatchArray(['drives' => 0, 'firstDriveDate' => null, 'lastDriveDate' => null])
        ->and(Booking::query()->count())->toBe(2);
});
