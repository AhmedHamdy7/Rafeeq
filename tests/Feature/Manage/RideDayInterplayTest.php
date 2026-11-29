<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\OwedRides;
use Carbon\CarbonImmutable;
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
    $this->price = (int) Booking::query()->findOrFail($this->goingBooking)->price_snapshot_piastres;
});

function msRunningLatePast(string $tripId, int $passedMinutes, int $lateMinutes): void
{
    $at = CarbonImmutable::now()->subMinutes($passedMinutes);

    ScheduledTrip::query()->whereKey($tripId)->update([
        'departure_at' => $at,
        'departure_local' => $at->setTimezone('Africa/Cairo'),
        'running_late_minutes' => $lateMinutes,
        'running_late_at' => now()->subMinutes($passedMinutes + 5),
    ]);
}

it('counts a running-late drive whose time has passed as the next drive of a delete, priced from its scheduled time', function () {
    msRunningLatePast((string) $this->going->id, 10, 20);
    msLeaveIn((string) $this->return->id, 30 * 60);

    $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/delete-preview")
        ->assertOk()
        ->assertJsonPath('data.nextDriveAt', ScheduledTrip::query()->findOrFail($this->going->id)->departure_at->toIso8601String())
        ->assertJsonPath('data.notice', 'late')
        ->assertJsonPath('data.feePiastres', intdiv($this->price * 25, 100));

    $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk();
    passUndoWindow();

    expect(Booking::query()->findOrFail($this->goingBooking)->status)->toBe(BookingStatus::CancelledByDriver)
        ->and(msDriverFees())->toBe(intdiv($this->price * 25, 100));
});

it('ignores a drive whose time has passed when nobody declared running late', function () {
    msRunningLatePast((string) $this->going->id, 10, 0);
    msLeaveIn((string) $this->return->id, 30 * 60);

    $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/delete-preview")
        ->assertOk()
        ->assertJsonPath('data.nextDriveAt', ScheduledTrip::query()->findOrFail($this->return->id)->departure_at->toIso8601String())
        ->assertJsonPath('data.notice', 'free');
});

it('charges a pause from today on a running-late drive still to come', function () {
    $today = now('Africa/Cairo')->toDateString();
    $first = msTrip($this->pair['going'], 0);

    if ($first->trip_date->toDateString() !== $today) {
        $first->forceFill(['trip_date' => $today])->save();
    }

    $booking = msBook($this->driverToken, verifiedPassenger('01100000005', device: 'pax-5'), $this->pair['going'], (string) $first->id);
    msRunningLatePast((string) $first->id, 10, 20);

    pauseToday($this->driverToken, $this->pair['going'])->assertOk();

    expect(msDriverFees())->toBe(intdiv($this->price * 25, 100))
        ->and(Booking::query()->findOrFail($booking)->status)->toBe(BookingStatus::CancelledByDriver);
});

it('moves her owed rides off the bookings a delete cancels, and keeps them owed', function () {
    msLeaveIn((string) $this->going->id, 30 * 60);
    $ride = UnpaidRide::factory()->create(['booking_id' => $this->returnBooking]);
    $passenger = (string) $ride->passenger_user_id;
    OwedRides::refresh($passenger, (string) $ride->driver_user_id);

    expect($ride->fresh()->settle_booking_id)->not->toBeNull();

    $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk();
    passUndoWindow();

    expect($ride->fresh()->settle_booking_id)->toBeNull()
        ->and($ride->fresh()->status)->toBe(UnpaidRideStatus::Open)
        ->and((int) Booking::query()->where('passenger_user_id', $passenger)->sum('owed_rides_piastres'))->toBe(0);
});

it('moves her owed rides off the bookings a pause frees on its date', function () {
    $from = msTrip($this->pair['going'], 1)->trip_date->toDateString();
    $ride = UnpaidRide::factory()->create(['booking_id' => $this->returnBooking]);
    $passenger = (string) $ride->passenger_user_id;
    OwedRides::refresh($passenger, (string) $ride->driver_user_id);

    $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/pause", ['from' => $from])->assertOk();

    $this->travelTo(CarbonImmutable::parse($from, 'Africa/Cairo')->startOfDay()->addMinute());
    $this->artisan('commutes:apply-pauses')->assertExitCode(0);

    expect($ride->fresh()->settle_booking_id)->toBeNull()
        ->and($ride->fresh()->status)->toBe(UnpaidRideStatus::Open)
        ->and((int) Booking::query()->where('passenger_user_id', $passenger)->sum('owed_rides_piastres'))->toBe(0);
});

it('bumps each rider once for a whole delete, however many of her bookings it cancels', function () {
    $passenger = (string) Booking::query()->findOrFail($this->goingBooking)->passenger_user_id;

    $this->withToken($this->driverToken)->deleteJson("/api/v1/commutes/{$this->pair['going']}")->assertOk();

    $keys = fn () => OutboxEvent::query()
        ->where('type', OutboxEventType::CardUpdated->value)
        ->where('dedupe_key', 'like', "card:{$passenger}:booking:%")
        ->pluck('dedupe_key');
    $before = $keys();

    passUndoWindow();

    $versions = $keys()->diff($before)
        ->map(fn (string $key): string => (string) str($key)->afterLast(':'))
        ->unique();

    expect(Booking::query()->where('passenger_user_id', $passenger)->where('status', BookingStatus::CancelledByDriver->value)->count())->toBe(2)
        ->and($versions)->toHaveCount(1);
});

it('leaves no card update behind when a cancelled day is undone', function () {
    $cards = fn (): array => OutboxEvent::query()->where('type', OutboxEventType::CardUpdated->value)->orderBy('id')->pluck('dedupe_key')->all();
    $before = $cards();

    $response = $this->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel", ['legs' => 'both'])->assertOk();

    expect(count($cards()))->toBeGreaterThan(count($before));

    $this->withToken($this->driverToken)->postJson('/api/v1/undo/'.$response->json('meta.undo.token'))->assertOk();

    expect($cards())->toBe($before);
});
