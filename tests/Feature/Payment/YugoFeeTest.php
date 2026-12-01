<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminAction;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Payment\Actions\SettleBookingAction;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtPayment;
use App\Domains\Payment\Models\FeePaymentMethod;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\SettlementWeek;
use App\Livewire\Admin\PaymentMethods;
use App\Livewire\Admin\Payments;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('documents');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->trips = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->get();

    FeePaymentMethod::query()->where('key', 'instapay')->update(['pay_to' => 'yugo@instapay', 'open_url' => 'https://ipn.eg/S/yugo/instapay/1', 'active' => true]);
    FeePaymentMethod::query()->where('key', 'vodafone_cash')->update(['pay_to' => '01099998888', 'active' => true]);
});

function feeRider(string $phone, string $device, string $commuteId, string $tripId, string $driverToken): Booking
{
    $token = verifiedPassenger($phone, device: $device);

    return Booking::query()->findOrFail(approveSeat($driverToken, requestSeat($token, $commuteId, ['scheduledTripId' => $tripId])->json('data.id')));
}

function feeDebt(string $token, array $headers = []): array
{
    return test()->flushHeaders()->withToken($token)->withHeaders($headers)->getJson('/api/v1/account/debt')->assertOk()->json('data');
}

it('shows the driver what is owed now, what Friday will bring, the frozen rate and this week by drive', function () {
    $dropped = feeRider('01112223344', 'pax-1', $this->commuteId, $this->trips[0]->id, $this->driverToken);
    $booked = feeRider('01112223355', 'pax-2', $this->commuteId, $this->trips[1]->id, $this->driverToken);

    app(SettleBookingAction::class)->execute($dropped);

    $debt = feeDebt($this->driverToken);
    $driver = $debt['driver'];
    $fee = (int) $dropped->platform_fee_snapshot_piastres;
    $upcoming = (int) $booked->platform_fee_snapshot_piastres;

    expect($driver['owedNowPiastres'])->toBe($fee)
        ->and($driver['projectedByFridayPiastres'])->toBe($fee + $upcoming)
        ->and($driver['rate'])->toBe([
            'percent' => 20,
            'minPiastres' => 800,
            'perRiderPiastres' => (int) $this->trips[1]->commission_piastres,
        ])
        ->and($driver['commissionPercent'])->toBe(20)
        ->and($driver['commissionMinPiastres'])->toBe(800)
        ->and($driver['lastPayment'])->toBeNull()
        ->and($driver['stopsDrivingAt'])->toBeNull()
        ->and($driver['week']['from'])->toBe('2026-12-05')
        ->and($driver['week']['to'])->toBe('2026-12-11')
        ->and($driver['week']['drives'])->toHaveCount(2)
        ->and($driver['week']['drives'][0])->toMatchArray(['tripId' => $this->trips[0]->id, 'leg' => 'going', 'feePiastres' => $fee, 'owed' => true])
        ->and($driver['week']['drives'][1])->toMatchArray(['tripId' => $this->trips[1]->id, 'feePiastres' => $upcoming, 'owed' => false])
        ->and($driver['week']['drives'][0]['riders'])->toHaveCount(1)
        ->and($debt['passenger']['rate'])->toBeNull();
});

it('lists the switched-on payment methods in order, filled with the amount owed and a stable reference', function () {
    owe($this->driver->id, 5_050);

    $debt = feeDebt($this->driverToken);

    expect($debt['reference'])->toMatch('/^[A-Z]{2,6}-\d{4}$/')
        ->and(feeDebt($this->driverToken)['reference'])->toBe($debt['reference'])
        ->and($this->driver->refresh()->payment_reference)->toBe($debt['reference'])
        ->and(array_column($debt['paymentMethods'], 'id'))->toBe(['instapay', 'vodafone_cash'])
        ->and($debt['paymentMethods'][0])->toMatchArray([
            'type' => 'instapay',
            'label' => 'InstaPay',
            'payTo' => 'yugo@instapay',
            'reference' => $debt['reference'],
            'openUrl' => 'https://ipn.eg/S/yugo/instapay/1',
            'ussd' => null,
        ])
        ->and($debt['paymentMethods'][0]['instructions'])->toContain($debt['reference'])
        ->and($debt['paymentMethods'][1])->toMatchArray([
            'type' => 'vodafone_cash',
            'payTo' => '01099998888',
            'reference' => null,
            'openUrl' => null,
            'ussd' => '*9*7*01099998888*51#',
        ])
        ->and($debt['paymentMethods'][0]['instructionsIos'])->toBeNull()
        ->and($debt['paymentMethods'][1]['instructionsIos'])->toContain('01099998888')->toContain('Vodafone Cash app')
        ->and($debt['paymentMethods'][1])->not->toHaveKey('feePiastres');

    FeePaymentMethod::query()->where('key', 'vodafone_cash')->update(['position' => 0]);

    $arabic = feeDebt($this->driverToken, ['Accept-Language' => 'ar']);

    expect(array_column($arabic['paymentMethods'], 'id'))->toBe(['vodafone_cash', 'instapay'])
        ->and($arabic['paymentMethods'][0]['label'])->toBe('فودافون كاش');
});

it('lists the method he paid with last first (step 5)', function () {
    owe($this->driver->id, 5_050);
    DebtPayment::factory()->create(['user_id' => $this->driver->id, 'payment_method_id' => 'vodafone_cash']);

    $methods = feeDebt($this->driverToken)['paymentMethods'];

    expect(array_column($methods, 'id'))->toBe(['vodafone_cash', 'instapay'])
        ->and(array_column($methods, 'lastUsed'))->toBe([true, false]);
});

it('never hands the app an InstaPay link outside ipn.eg', function () {
    FeePaymentMethod::query()->where('key', 'instapay')->update(['open_url' => 'https://ipn.eg.evil.example/S/x']);

    expect(feeDebt($this->driverToken)['paymentMethods'][0]['openUrl'])->toBeNull();
});

it('takes a payment with the method used and its screenshot, the reference optional', function () {
    owe($this->driver->id, 1_800);

    $pay = fn (array $body) => test()->flushHeaders()->withToken($this->driverToken)->postJson('/api/v1/account/debt/payments', [
        'side' => 'driver',
        'amountPiastres' => 1_800,
        'receiptImage' => UploadedFile::fake()->image('receipt.jpg', 600, 900),
        ...$body,
    ]);

    $pay(['paymentMethodId' => 'instapay', 'receiptImage' => null])->assertStatus(422)->assertJsonValidationErrors('receiptImage', 'error.fields');
    $pay(['paymentMethodId' => 'western_union'])->assertStatus(422)->assertJsonPath('error.fields.paymentMethodId.0', 'PAYMENT_METHOD_UNKNOWN');

    $pay(['paymentMethodId' => 'vodafone_cash'])
        ->assertStatus(201)
        ->assertJsonPath('data.paymentMethodId', 'vodafone_cash')
        ->assertJsonPath('data.reference', null)
        ->assertJsonPath('data.owedPiastres', 1_800)
        ->assertJsonPath('data.status', 'pending_confirmation')
        ->assertJsonPath('data.hasReceipt', true);

    expect(feeDebt($this->driverToken)['driver']['lastPayment'])->toMatchArray(['amountPiastres' => 1_800, 'status' => 'pending_confirmation']);
});

it('refuses a short payment with what arrived taken off and what is still owed, and tells the driver why', function () {
    config(['rafeeq.testing.api' => true]);
    owe($this->driver->id, 5_100);

    $id = test()->flushHeaders()->withToken($this->driverToken)->postJson('/api/v1/account/debt/payments', [
        'side' => 'driver', 'amountPiastres' => 5_100, 'paymentMethodId' => 'instapay',
        'receiptImage' => UploadedFile::fake()->image('receipt.jpg', 600, 900),
    ])->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/debt/payments/{$id}/reject", [
        'reasonCode' => 'amount_short', 'receivedPiastres' => 5_000,
    ])->assertOk()
        ->assertJsonPath('data.status', 'part_paid')
        ->assertJsonPath('data.reasonCode', 'amount_short')
        ->assertJsonPath('data.receivedPiastres', 5_000)
        ->assertJsonPath('data.stillOwedPiastres', 100);

    $push = Notification::query()->where('user_id', $this->driver->id)->where('type', 'debt_payment_rejected')->where('channel', 'in_app')->sole();

    expect(DebtLedger::owedBy($this->driver, DebtSide::Driver))->toBe(100)
        ->and($push->data['reasonCode'])->toBe('amount_short')
        ->and($push->data['stillOwedPiastres'])->toBe('100');
});

it('lets finance refuse with a reason code and the amount that arrived', function () {
    owe($this->driver->id, 5_100);
    $payment = DebtPayment::factory()->create(['user_id' => $this->driver->id, 'side' => DebtSide::Driver, 'amount_piastres' => 5_100]);

    actingAsAdmin(adminWithRole(AdminRole::Finance));

    Livewire::test(Payments::class)
        ->call('openRefuse', $payment->id)
        ->set('reasonCode', 'amount_short')
        ->call('refuse', $payment->id)
        ->assertHasErrors('receivedEgp')
        ->set('receivedEgp', '50')
        ->call('refuse', $payment->id)
        ->assertHasNoErrors();

    expect($payment->refresh()->status->value)->toBe('part_paid')
        ->and($payment->received_piastres)->toBe(5_000)
        ->and($payment->still_owed_piastres)->toBe(100)
        ->and(DebtLedger::owedBy($this->driver, DebtSide::Driver))->toBe(100);

    $other = DebtPayment::factory()->create(['user_id' => $this->driver->id, 'side' => DebtSide::Driver, 'amount_piastres' => 100]);

    Livewire::test(Payments::class)
        ->call('openRefuse', $other->id)
        ->set('reasonCode', 'unreadable')
        ->call('refuse', $other->id)
        ->assertHasNoErrors();

    expect($other->refresh()->status->value)->toBe('rejected')
        ->and($other->received_piastres)->toBeNull()
        ->and(DebtLedger::owedBy($this->driver, DebtSide::Driver))->toBe(100);
});

it('gives the statement history per week with open, paid and part paid', function () {
    $current = SettlementWeek::current();
    owe($this->driver->id, 1_800, weeksAgo: 2);
    owe($this->driver->id, 1_000, weeksAgo: 1);
    DebtLedger::credit($this->driver, DebtEntryType::Payment, 1_000, 'instapay_payment', side: DebtSide::Driver);
    DebtPayment::factory()->create(['user_id' => $this->driver->id, 'side' => DebtSide::Driver, 'amount_piastres' => 1_000, 'payment_method_id' => 'instapay']);

    $weeks = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/account/debt/statements')->assertOk()->json('data.weeks');

    expect($weeks)->toHaveCount(8)
        ->and($weeks[0])->toMatchArray(['from' => $current, 'totalPiastres' => 0, 'status' => 'paid'])
        ->and($weeks[0]['payments'])->toHaveCount(1)
        ->and($weeks[0]['payments'][0])->toMatchArray(['method' => 'instapay', 'amountPiastres' => 1_000, 'status' => 'pending_confirmation'])
        ->and($weeks[1])->toMatchArray(['from' => SettlementWeek::shift($current, -1), 'totalPiastres' => 1_000, 'paidPiastres' => 0, 'status' => 'open'])
        ->and($weeks[2])->toMatchArray(['from' => SettlementWeek::shift($current, -2), 'totalPiastres' => 1_800, 'paidPiastres' => 1_000, 'status' => 'part_paid'])
        ->and($weeks[2]['to'])->toBe(CarbonImmutable::parse(SettlementWeek::shift($current, -2))->addDays(6)->toDateString());
});

it('closes new requests once the Friday passes unpaid, keeps booked drives, says when driving stops, and reopens on payment', function () {
    owe($this->driver->id, 1_800, weeksAgo: 1);

    $this->artisan('payments:sweep-debts')->assertSuccessful();

    expect(CommuteOffer::query()->findOrFail($this->commuteId)->intake)->toBe(CommuteIntake::PausedForFee)
        ->and(feeDebt($this->driverToken)['driver']['stopsDrivingAt'])->toBe(SettlementWeek::dueAt(SettlementWeek::current())->utc()->toIso8601String())
        ->and(feeDebt($this->driverToken)['driver']['lateFeePiastres'])->toBe(180);

    requestSeat(verifiedPassenger('01112223366', device: 'pax-3'), $this->commuteId, ['scheduledTripId' => $this->trips[0]->id])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'COMMUTE_NOT_TAKING_REQUESTS');

    DebtLedger::credit($this->driver, DebtEntryType::Payment, 1_980, 'instapay_payment', side: DebtSide::Driver);

    expect(CommuteOffer::query()->findOrFail($this->commuteId)->intake)->toBe(CommuteIntake::Open);
});

it('lets finance add, order and switch off payment methods, audited, and keeps the page from other staff', function () {
    actingAsAdmin(adminWithRole(AdminRole::Finance));

    Livewire::test(PaymentMethods::class)
        ->call('create')
        ->set('key', 'bank_transfer')
        ->set('type', 'bank_transfer')
        ->set('label', 'Bank transfer')
        ->set('payTo', 'EG3800190005')
        ->set('position', 0)
        ->call('save')
        ->assertHasNoErrors();

    expect(array_column(feeDebt($this->driverToken)['paymentMethods'], 'id'))->toBe(['bank_transfer', 'instapay', 'vodafone_cash'])
        ->and(AdminAction::query()->where('action', 'payment_method.create')->exists())->toBeTrue();

    $bank = FeePaymentMethod::query()->where('key', 'bank_transfer')->sole();

    Livewire::test(PaymentMethods::class)->call('edit', $bank->id)->set('active', false)->call('save')->assertHasNoErrors();

    expect(array_column(feeDebt($this->driverToken)['paymentMethods'], 'id'))->toBe(['instapay', 'vodafone_cash']);

    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(PaymentMethods::class)->assertForbidden();
});
