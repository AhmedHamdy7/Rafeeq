<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Reliability\Models\ReliabilityEvent;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->pair = msPair();
    $this->driverToken = $this->pair['driverToken'];
    $this->going = msTrip($this->pair['going'], 2);
    $this->date = $this->going->trip_date->toDateString();
    $this->return = msTripOnDate($this->pair['return'], $this->date);

    $this->paxToken = verifiedPassenger('01112223344');
    $this->goingBooking = msBook($this->driverToken, $this->paxToken, $this->pair['going'], (string) $this->going->id);
    $this->returnBooking = msBook($this->driverToken, $this->paxToken, $this->pair['return'], (string) $this->return->id);
    $this->later = msTrip($this->pair['going'], 4);
    $this->laterBooking = msBook($this->driverToken, verifiedPassenger('01100000005', device: 'pax-5'), $this->pair['going'], (string) $this->later->id);
    $this->price = (int) Booking::query()->findOrFail($this->goingBooking)->price_snapshot_piastres;
});

it('previews delete with the riders, the next drive and the fee by its notice', function (int $hours, string $notice, int $percent) {
    msLeaveIn((string) $this->return->id, $hours * 60);
    msLeaveIn((string) $this->going->id, $hours * 60 + 120);

    $preview = $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/delete-preview")
        ->assertOk()->json('data');

    expect($preview['riders'])->toHaveCount(2)
        ->and($preview['riders'][0])->toHaveKeys(['firstName', 'weekdays'])
        ->and($preview['nextDriveAt'])->toBe(ScheduledTrip::query()->findOrFail($this->return->id)->departure_at->toIso8601String())
        ->and($preview['notice'])->toBe($notice)
        ->and($preview['feePercent'])->toBe($percent)
        ->and($preview['feePiastres'])->toBe(intdiv($this->price * $percent, 100));
})->with([[30, 'free', 0], [20, 'partial', 10], [5, 'late', 25]]);

it('picks the next drive of either direction that has a rider, and ignores drives with nobody', function () {
    $empty = msTrip($this->pair['going'], 0);
    msLeaveIn((string) $empty->id, 60);
    msLeaveIn((string) $this->return->id, 5 * 60);

    $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['return']}/delete-preview")
        ->assertOk()
        ->assertJsonPath('data.nextDriveAt', ScheduledTrip::query()->findOrFail($this->return->id)->departure_at->toIso8601String())
        ->assertJsonPath('data.feePercent', 25);
});

it('is free with no riders', function () {
    Booking::query()->update(['status' => BookingStatus::CancelledByPassenger->value]);
    msLeaveIn((string) $this->going->id, 60);

    $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/delete-preview")
        ->assertOk()->assertJsonPath('data.feePiastres', 0)->assertJsonPath('data.notice', 'free')->assertJsonPath('data.nextDriveAt', null);
});

it('archives both directions at once and tells, frees and charges only after the undo window', function () {
    msLeaveIn((string) $this->going->id, 5 * 60);

    $response = $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk();

    expect($response->json('meta.undo.token'))->toBeString()
        ->and(CommuteOffer::query()->findOrFail($this->pair['going'])->status)->toBe(CommuteOfferStatus::Archived)
        ->and(CommuteOffer::query()->findOrFail($this->pair['return'])->status)->toBe(CommuteOfferStatus::Archived)
        ->and(Booking::query()->findOrFail($this->goingBooking)->status)->toBe(BookingStatus::Confirmed)
        ->and(msDriverFees())->toBe(0)
        ->and(Notification::query()->where('type', 'commute_deleted_seat_cancelled')->count())->toBe(0);

    passUndoWindow();

    expect(Booking::query()->findOrFail($this->goingBooking)->status)->toBe(BookingStatus::CancelledByDriver)
        ->and(Booking::query()->findOrFail($this->returnBooking)->status)->toBe(BookingStatus::CancelledByDriver)
        ->and(Booking::query()->findOrFail($this->laterBooking)->status)->toBe(BookingStatus::CancelledByDriver)
        ->and(Booking::query()->findOrFail($this->goingBooking)->cancellation_fee_piastres)->toBe(0)
        ->and(ScheduledTrip::query()->findOrFail($this->later->id)->status)->toBe(ScheduledTripStatus::Cancelled)
        ->and(msDriverFees())->toBe(intdiv($this->price * 25, 100))
        ->and(ReliabilityEvent::query()->where('role', 'passenger')->count())->toBe(0)
        ->and(ReliabilityEvent::query()->where('role', 'driver')->count())->toBe(1)
        ->and(SeatRequest::query()->whereIn('status', [SeatRequestStatus::Approved->value, SeatRequestStatus::Pending->value])->count())->toBe(0)
        ->and(Notification::query()->where('type', 'commute_deleted_seat_cancelled')->where('channel', 'in_app')->count())->toBe(2);
});

it('charges nothing and records nothing when the next drive is a day away', function () {
    msLeaveIn((string) $this->going->id, 30 * 60);
    msLeaveIn((string) $this->return->id, 40 * 60);

    $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk();
    passUndoWindow();

    expect(msDriverFees())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0);
});

it('undoes a delete inside the window exactly, with nothing told or charged', function () {
    msLeaveIn((string) $this->going->id, 5 * 60);

    $token = $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk()->json('meta.undo.token');

    $this->withToken($this->driverToken)->postJson("/api/v1/undo/{$token}")->assertOk();
    passUndoWindow();

    expect(CommuteOffer::query()->findOrFail($this->pair['going'])->status)->toBe(CommuteOfferStatus::Active)
        ->and(CommuteOffer::query()->findOrFail($this->pair['return'])->status)->toBe(CommuteOfferStatus::Active)
        ->and(CommuteOffer::query()->findOrFail($this->pair['return'])->return_of_commute_id)->toBe($this->pair['going'])
        ->and(Booking::query()->whereIn('id', [$this->goingBooking, $this->returnBooking, $this->laterBooking])->where('status', BookingStatus::Confirmed->value)->count())->toBe(3)
        ->and(ScheduledTrip::query()->findOrFail($this->later->id)->status)->toBe(ScheduledTripStatus::Scheduled)
        ->and(SeatRequest::query()->where('status', SeatRequestStatus::Approved->value)->count())->toBe(3)
        ->and(msDriverFees())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0)
        ->and(Notification::query()->where('type', 'commute_deleted_seat_cancelled')->count())->toBe(0)
        ->and(OutboxEvent::query()->whereNull('published_at')->count())->toBe(0);
});

it('refuses while a drive of either direction is live', function () {
    ScheduledTrip::query()->whereKey($this->return->id)->update(['status' => ScheduledTripStatus::InProgress->value]);

    $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")
        ->assertStatus(409)->assertJsonPath('error.code', 'COMMUTE_LIVE');

    expect(CommuteOffer::query()->findOrFail($this->pair['going'])->status)->toBe(CommuteOfferStatus::Active);
});

it('shows the rider her deleted trip with no fee, the reason and other rides', function () {
    $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk();
    passUndoWindow();

    $booking = $this->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->goingBooking}")->assertOk()->json('data');

    expect($booking['status'])->toBe('CANCELLED_BY_DRIVER')
        ->and($booking['displacementReason'])->toBe('commute_deleted')
        ->and($booking['card']['reason'])->toBe('trip_deleted')
        ->and($booking['alternatives'])->toHaveKeys(['count', 'fromDate'])
        ->and($booking['cancellationFeePiastres'])->toBe(0);
});
