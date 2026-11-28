<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->rider = User::query()->where('phone_e164', '+201112223344')->sole();

    $this->waiting = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => $this->rider->id,
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::SUNDAY | DaysMask::TUESDAY,
        'responded_at' => now(),
    ]);
});

function nextTripOn(string $commuteId, Weekday $weekday): ScheduledTrip
{
    return ScheduledTrip::query()
        ->where('commute_offer_id', $commuteId)
        ->orderBy('trip_date')
        ->get()
        ->first(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $weekday);
}

it('leaves one weekday and keeps her place on the others', function () {
    test()->withToken($this->riderToken)
        ->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/tue")
        ->assertOk()
        ->assertJsonPath('data.status', 'WAITLISTED')
        ->assertJsonPath('data.waitingWeekdays', ['sun']);
});

it('ends the waiting request when she leaves its last weekday', function () {
    test()->withToken($this->riderToken)->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/tue")->assertOk();

    test()->withToken($this->riderToken)
        ->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/sun")
        ->assertOk()
        ->assertJsonPath('data.status', 'WITHDRAWN')
        ->assertJsonPath('data.waitingWeekdays', []);
});

it('leaves her booked days untouched', function () {
    $sunday = nextTripOn($this->commuteId, Weekday::Sun);

    $this->waiting->forceFill(['status' => SeatRequestStatus::Approved->value])->save();
    WaitingList::leave($this->waiting, [Weekday::Sun]);

    $booking = Booking::factory()->create([
        'scheduled_trip_id' => $sunday->id,
        'passenger_user_id' => $this->rider->id,
        'driver_profile_id' => $this->driver->id,
        'seat_request_id' => $this->waiting->id,
        'status' => BookingStatus::Confirmed,
    ]);

    test()->withToken($this->riderToken)
        ->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/tue")
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.waitingWeekdays', []);

    expect($booking->fresh()->status)->toBe(BookingStatus::Confirmed);
});

it('closes the open offers of the weekday she left, and only those', function () {
    $sunday = nextTripOn($this->commuteId, Weekday::Sun);
    $tuesday = nextTripOn($this->commuteId, Weekday::Tue);

    foreach ([$sunday, $tuesday] as $trip) {
        $offer = new SeatOffer;
        $offer->forceFill([
            'id' => (string) Str::ulid(),
            'scheduled_trip_id' => $trip->id,
            'seat_request_id' => $this->waiting->id,
            'status' => SeatOfferStatus::Open->value,
            'release_event_id' => (string) Str::ulid(),
        ])->save();
    }

    test()->withToken($this->riderToken)->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/tue")->assertOk();

    expect(SeatOffer::query()->where('scheduled_trip_id', $tuesday->id)->sole()->status)->toBe(SeatOfferStatus::Closed)
        ->and(SeatOffer::query()->where('scheduled_trip_id', $sunday->id)->sole()->status)->toBe(SeatOfferStatus::Open);
});

it('answers 404 for a weekday she is not waiting on, or that does not exist', function () {
    test()->withToken($this->riderToken)->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/mon")->assertNotFound();
    test()->withToken($this->riderToken)->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/someday")->assertNotFound();
    test()->withToken($this->driverToken)->deleteJson("/api/v1/seat-requests/{$this->waiting->id}/waitlist/tue")->assertNotFound();
});
