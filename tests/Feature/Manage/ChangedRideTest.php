<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->pair = msPair();
    $this->driverToken = $this->pair['driverToken'];
    $this->paxToken = verifiedPassenger('01112223344');

    $requestId = requestSeat($this->paxToken, $this->pair['going'], [
        'commitment' => 'every_week',
        'requestedDaysMask' => 127,
    ])->assertStatus(201)->json('data.id');

    $this->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/approve")->assertStatus(201);
    passUndoWindow();
});

it('shows a swapped-out rider the days she keeps and other rides, never the reason', function () {
    $out = msTrip($this->pair['going'], 3);
    $booking = Booking::query()->where('scheduled_trip_id', $out->id)->sole();
    $weekday = Weekday::of($out->trip_date);

    Booking::query()
        ->where('passenger_user_id', $booking->passenger_user_id)
        ->whereIn('scheduled_trip_id', ScheduledTrip::query()->where('commute_offer_id', $this->pair['going'])->select('id'))
        ->with('scheduledTrip')
        ->get()
        ->filter(fn (Booking $one) => Weekday::of($one->scheduledTrip->trip_date) === $weekday)
        ->each(fn (Booking $one) => $one->forceFill(['status' => BookingStatus::RemovedBySwap->value, 'cancel_code' => 'swapped_out', 'cancelled_reason' => 'swapped_out'])->save());

    $data = $this->withToken($this->paxToken)->getJson("/api/v1/bookings/{$booking->id}")->assertOk()->json('data');

    expect($data['status'])->toBe('REMOVED_BY_SWAP')
        ->and($data['card']['reason'])->toBe('seat_swapped_out')
        ->and($data['stillYours']['daysMask'] & $weekday->bit())->toBe(0)
        ->and($data['stillYours']['daysMask'])->toBeGreaterThan(0)
        ->and($data['stillYours']['pickupLocal'])->toMatch('/^\d{2}:\d{2}$/')
        ->and($data['stillYours']['pricePiastres'])->toBe((int) $booking->price_snapshot_piastres)
        ->and($data['alternatives'])->toHaveKeys(['count', 'weekday', 'aroundLocal'])
        ->and($data['alternatives']['weekday'])->toBe($weekday->value)
        ->and($data)->not->toHaveKey('swapReason');
});

it('sends nothing about a change on an ordinary booking', function () {
    $booking = Booking::query()->orderBy('id')->first();

    $data = $this->withToken($this->paxToken)->getJson("/api/v1/bookings/{$booking->id}")->assertOk()->json('data');

    expect($data['displacementReason'])->toBeNull()
        ->and($data['pausedFrom'])->toBeNull()
        ->and($data['stillYours'])->toBeNull()
        ->and($data['alternatives'])->toBeNull()
        ->and($data['card']['tag'])->toBe('BOOKED');
});
