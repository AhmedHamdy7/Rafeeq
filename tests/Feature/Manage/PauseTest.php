<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\PausedRider;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Notification\Models\Notification;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Reliability\Models\ReliabilityEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.testing.api' => true]);

    $this->pair = msPair();
    $this->driverToken = $this->pair['driverToken'];
    $this->paxToken = verifiedPassenger('01112223344');

    $requestId = requestSeat($this->paxToken, $this->pair['going'], [
        'commitment' => 'every_week',
        'requestedDaysMask' => 127,
    ])->assertStatus(201)->json('data.id');

    $this->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/approve")->assertStatus(201);
    passUndoWindow();

    $this->requestId = $requestId;
    $this->firstOff = msTrip($this->pair['going'], 2);
    $this->from = $this->firstOff->trip_date->toDateString();
    $this->before = msTrip($this->pair['going'], 1);
    $this->price = (int) Booking::query()->where('scheduled_trip_id', $this->firstOff->id)->value('price_snapshot_piastres');
});

function pausePax(): Booking
{
    return Booking::query()->where('scheduled_trip_id', test()->firstOff->id)->sole();
}

it('previews the pause with the days to choose, the riders told and the fee priced from the tap', function () {
    msLeaveIn((string) $this->firstOff->id, 12 * 60);

    $preview = $this->withToken($this->driverToken)
        ->getJson("/api/v1/commutes/{$this->pair['going']}/pause-preview?from={$this->from}")
        ->assertOk()->json('data');

    expect($preview['from'])->toBe($this->from)
        ->and($preview['dates'])->not->toBeEmpty()
        ->and($preview['dates'][0])->toHaveKeys(['date', 'hoursAway'])
        ->and($preview['riders'])->toHaveCount(1)
        ->and($preview['riders'][0])->toHaveKeys(['firstName', 'weekdays'])
        ->and($preview['feePiastres'])->toBe(intdiv($this->price * 10, 100))
        ->and($preview['notice'])->toBe('partial')
        ->and($preview['feePercent'])->toBe(10);
});

it('is free when the first day off is 34 hours away, and with no booked riders', function () {
    msLeaveIn((string) $this->firstOff->id, 34 * 60);

    $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/pause-preview?from={$this->from}")
        ->assertOk()->assertJsonPath('data.feePiastres', 0)->assertJsonPath('data.notice', 'free');

    Booking::query()->update(['status' => BookingStatus::CancelledByPassenger->value]);
    msLeaveIn((string) $this->firstOff->id, 3 * 60);

    $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/pause-preview?from={$this->from}")
        ->assertOk()->assertJsonPath('data.feePiastres', 0);
});

it('closes new requests at once, charges the fee now, tells the riders and keeps the drives until the date', function () {
    msLeaveIn((string) $this->firstOff->id, 12 * 60);

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])
        ->assertOk()
        ->assertJsonPath('data.intake', 'PAUSED_FOR_PAUSE')
        ->assertJsonPath('data.operation', 'RUNNING');

    foreach ([$this->pair['going'], $this->pair['return']] as $id) {
        $offer = CommuteOffer::query()->findOrFail($id);
        expect($offer->intake)->toBe(CommuteIntake::PausedForPause)
            ->and($offer->paused_from->toDateString())->toBe($this->from);
    }

    passUndoWindow();

    expect(msDriverFees())->toBe(intdiv($this->price * 10, 100))
        ->and(ReliabilityEvent::query()->where('cause', 'pause')->count())->toBe(1)
        ->and(Booking::query()->where('scheduled_trip_id', $this->firstOff->id)->sole()->status)->toBe(BookingStatus::Confirmed)
        ->and(Notification::query()->where('type', 'commute_pausing')->where('channel', 'in_app')->count())->toBe(1);

    requestSeat(verifiedPassenger('01100000002', device: 'pax-2'), $this->pair['going'], ['scheduledTripId' => (string) $this->before->id])
        ->assertStatus(409)->assertJsonPath('error.code', 'COMMUTE_NOT_TAKING_REQUESTS');
});

it('refuses to pause a trip that is already pausing, or a draft', function () {
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])
        ->assertStatus(409)->assertJsonPath('error.code', 'COMMUTE_NOT_PAUSABLE');

    CommuteOffer::query()->whereKey($this->pair['going'])->update(['status' => 'draft', 'intake' => 'open']);

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])
        ->assertStatus(409)->assertJsonPath('error.code', 'COMMUTE_NOT_PAUSABLE');
});

it('frees the seats on the date with no second fee, does not put her on the waiting list, and remembers her days', function () {
    msLeaveIn((string) $this->firstOff->id, 12 * 60);
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();
    $fee = msDriverFees();

    $this->withToken($this->driverToken)->postJson("/api/v1/testing/commutes/{$this->pair['going']}/pause/apply-now")->assertOk();
    passUndoWindow();

    $offer = CommuteOffer::query()->findOrFail($this->pair['going']);
    $booking = pausePax();

    expect($offer->operation)->toBe(CommuteOperation::Paused)
        ->and(CommuteOffer::query()->findOrFail($this->pair['return'])->operation)->toBe(CommuteOperation::Paused)
        ->and($booking->status)->toBe(BookingStatus::CancelledByDriver)
        ->and($booking->cancelled_reason)->toBe('commute_paused')
        ->and(Booking::query()->where('scheduled_trip_id', $this->before->id)->sole()->status)->toBe(BookingStatus::Confirmed)
        ->and(msDriverFees())->toBe($fee)
        ->and(ReliabilityEvent::query()->count())->toBe(1)
        ->and(SeatRequest::query()->findOrFail($this->requestId)->status)->not->toBe(SeatRequestStatus::Waitlisted)
        ->and(WaitlistEntry::query()->where('seat_request_id', $this->requestId)->count())->toBe(0)
        ->and(PausedRider::query()->where('commute_offer_id', $this->pair['going'])->sole()->weekdays_mask)->toBeGreaterThan(0);
});

it('cancels the pause when resumed before the date, refunds the fee and tells the riders their seats stay', function () {
    msLeaveIn((string) $this->firstOff->id, 12 * 60);
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();
    expect(msDriverFees())->toBeGreaterThan(0);

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/resume")
        ->assertOk()->assertJsonPath('data.intake', 'OPEN')->assertJsonPath('data.operation', 'RUNNING');
    passUndoWindow();

    $credits = (int) DebtEntry::query()->where('side', 'driver')->where('type', 'credit')->sum('amount_piastres');

    expect(CommuteOffer::query()->findOrFail($this->pair['return'])->intake)->toBe(CommuteIntake::Open)
        ->and(CommuteOffer::query()->findOrFail($this->pair['going'])->paused_from)->toBeNull()
        ->and(abs($credits))->toBe(msDriverFees())
        ->and(ReliabilityEvent::query()->counting()->count())->toBe(0)
        ->and(pausePax()->status)->toBe(BookingStatus::Confirmed)
        ->and(Notification::query()->where('type', 'commute_pause_cancelled')->where('channel', 'in_app')->count())->toBe(1);
});

it('applies a pause from the sweep only once its first day off has come', function () {
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();

    $this->artisan('commutes:apply-pauses')->assertExitCode(0);
    expect(CommuteOffer::query()->findOrFail($this->pair['going'])->operation)->toBe(CommuteOperation::Running);

    $this->travelTo(CarbonImmutable::parse($this->from, 'Africa/Cairo')->startOfDay()->addMinute());
    $this->artisan('commutes:apply-pauses')->assertExitCode(0);

    expect(CommuteOffer::query()->findOrFail($this->pair['going'])->operation)->toBe(CommuteOperation::Paused)
        ->and(CommuteOffer::query()->findOrFail($this->pair['return'])->operation)->toBe(CommuteOperation::Paused);
});

it('offers the paused riders their days back first on resume and opens requests at once', function () {
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();
    $this->withToken($this->driverToken)->postJson("/api/v1/testing/commutes/{$this->pair['going']}/pause/apply-now")
        ->assertOk()->assertJsonPath('data.operation', 'PAUSED');

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/resume")
        ->assertOk()->assertJsonPath('data.intake', 'OPEN')->assertJsonPath('data.operation', 'RUNNING');
    passUndoWindow();

    $offers = SeatOffer::query()->where('seat_request_id', $this->requestId)->get();

    expect($offers)->not->toBeEmpty()
        ->and($offers->every(fn (SeatOffer $offer): bool => $offer->source === SeatOfferSource::DriverResume))->toBeTrue()
        ->and($offers->every(fn (SeatOffer $offer): bool => $offer->head_start_until !== null))->toBeTrue()
        ->and(Notification::query()->where('type', 'commute_resumed_seat_back')->where('channel', 'in_app')->count())->toBe(1)
        ->and(Notification::query()->where('type', 'seat_offered')->count())->toBe(0)
        ->and(PausedRider::query()->whereNull('offered_at')->count())->toBe(0);

    $next = ScheduledTrip::query()->where('commute_offer_id', $this->pair['going'])->where('departure_at', '>', now())->orderBy('departure_at')->first();

    requestSeat(verifiedPassenger('01100000002', device: 'pax-2'), $this->pair['going'], ['scheduledTripId' => (string) $next->id])
        ->assertStatus(201);
});

it('shows the pending pause on the driver home with the riders told, ahead of the next drive', function () {
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();

    $home = $this->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data');

    expect($home['pause']['state'])->toBe('pausing')
        ->and($home['pause']['from'])->toBe($this->from)
        ->and($home['pause']['toldRiders'])->toHaveCount(1)
        ->and($home['upNext']['homeCard']['card']['reason'])->toBe('trip_pausing');
});

it('shows the passenger her pause notice on the booking', function () {
    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();

    $booking = $this->withToken($this->paxToken)->getJson('/api/v1/bookings/'.pausePax()->id)->assertOk()->json('data');

    expect($booking['pausedFrom'])->toBe($this->from)
        ->and($booking['lastRideBeforePause']['date'])->toBe($this->before->trip_date->toDateString())
        ->and($booking['lastRideBeforePause']['pickupLocal'])->toMatch('/^\d{2}:\d{2}$/')
        ->and($booking['alternatives'])->toHaveKeys(['count', 'fromDate'])
        ->and($booking['card']['reason'])->toBe('trip_pausing');
});

it('undoes a scheduled pause: open again, no pause date, the fee voided and nobody told', function () {
    msLeaveIn((string) $this->firstOff->id, 12 * 60);
    $driverId = (string) CommuteOffer::query()->findOrFail($this->pair['going'])->driver_profile_id;
    $balanceBefore = DebtLedger::balanceOf($driverId, DebtSide::Driver);
    $feesBefore = msDriverFees();

    $response = $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $this->from])->assertOk();
    $token = $response->json('meta.undo.token');

    expect($token)->toBeString()
        ->and(msDriverFees())->toBeGreaterThan($feesBefore);

    $this->withToken($this->driverToken)->postJson("/api/v1/undo/{$token}")->assertOk();

    foreach ([$this->pair['going'], $this->pair['return']] as $id) {
        $offer = CommuteOffer::query()->findOrFail($id);
        expect($offer->intake)->toBe(CommuteIntake::Open)
            ->and($offer->paused_from)->toBeNull()
            ->and((int) $offer->pause_fee_piastres)->toBe(0);
    }

    passUndoWindow();

    expect(DebtLedger::balanceOf($driverId, DebtSide::Driver))->toBe($balanceBefore)
        ->and(Notification::query()->where('type', 'commute_pausing')->exists())->toBeFalse()
        ->and(ReliabilityEvent::query()->whereNull('reversed_at')->where('cause', 'pause')->exists())->toBeFalse()
        ->and(Notification::query()->where('type', 'commute_pause_cancelled')->exists())->toBeFalse();
});

it('has no undo on a pause that starts today', function () {
    $today = CarbonImmutable::now('Africa/Cairo')->toDateString();

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $today])
        ->assertOk()
        ->assertJsonPath('meta.undo', null);
});
