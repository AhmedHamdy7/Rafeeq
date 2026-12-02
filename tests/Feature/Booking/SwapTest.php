<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CommuteSwapStatus;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\CommuteSwap;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Group\Actions\AddMemberToGroupAction;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tuesdays = ScheduledTrip::query()
        ->where('commute_offer_id', $this->commuteId)
        ->where('departure_at', '>', now())
        ->orderBy('trip_date')
        ->get()
        ->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === Weekday::Tue)
        ->values();

    $this->tuesdays->first()->forceFill(['departure_at' => now()->addDays(2)])->save();

    $this->sara = User::factory()->woman()->create(['public_first_name' => 'Sara']);
    $saraRequest = SeatRequest::factory()->approved()->create([
        'passenger_user_id' => $this->sara->id,
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY,
    ]);
    $this->saraMember = app(AddMemberToGroupAction::class)->execute($saraRequest, CommuteOffer::query()->findOrFail($this->commuteId));

    foreach ($this->tuesdays as $trip) {
        Booking::factory()->create([
            'scheduled_trip_id' => $trip->id,
            'passenger_user_id' => $this->sara->id,
            'driver_profile_id' => $this->driver->id,
            'seat_request_id' => $saraRequest->id,
            'status' => BookingStatus::Confirmed,
        ]);
        $trip->forceFill(['seats_taken' => $trip->seats_total])->save();
    }

    $this->hanaToken = verifiedPassenger('01111111111', device: 'pax-hana');
    $this->hana = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => User::query()->where('phone_e164', '+201111111111')->value('id'),
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY,
        'responded_at' => now()->subDays(3),
    ]);

    $this->nadia = SeatRequest::factory()->waitlisted()->create([
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY,
        'responded_at' => now()->subDays(10),
    ]);
});

function swapBody(array $overrides = []): array
{
    return [
        'inSeatRequestId' => test()->hana->id,
        'outMembershipId' => test()->saraMember->id,
        'scope' => 'every_weekday',
        'weekday' => 'tue',
        'reason' => 'Late three times this month',
        ...$overrides,
    ];
}

function postSwap(array $overrides = [])
{
    return test()->flushHeaders()->withToken(test()->driverToken)->postJson('/api/v1/driver/commutes/'.test()->commuteId.'/swaps', swapBody($overrides));
}

it('previews when the swap starts and which days she keeps', function () {
    test()->withToken($this->driverToken)
        ->getJson("/api/v1/driver/commutes/{$this->commuteId}/swaps/preview?".http_build_query(swapBody()))
        ->assertOk()
        ->assertJsonPath('data.startsDate', $this->tuesdays->first()->trip_date->toDateString())
        ->assertJsonPath('data.allowed', true)
        ->assertJsonPath('data.nextPossibleDate', null)
        ->assertJsonPath('data.outRiderOtherDays', []);
});

it('refuses a swap under 16 hours before the first ride, with the next possible date', function () {
    $this->tuesdays->first()->forceFill(['departure_at' => now()->addHours(10)->addMinutes(5)])->save();

    postSwap()
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'SWAP_TOO_LATE')
        ->assertJsonPath('error.fields.hoursAway.0', '10')
        ->assertJsonPath('error.fields.nextPossibleDate.0', $this->tuesdays->get(1)->trip_date->toDateString());

    postSwap(['date' => $this->tuesdays->get(1)->trip_date->toDateString()])->assertStatus(201);
});

it('refuses a rider who is not booked on that day', function () {
    $second = $this->tuesdays->get(1);
    Booking::query()->where('scheduled_trip_id', $second->id)->update(['status' => BookingStatus::CancelledByPassenger->value]);

    postSwap(['scope' => 'one_date', 'weekday' => null, 'date' => $second->trip_date->toDateString()])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'SWAP_RIDER_NOT_BOOKED');
});

it('requires a reason', function () {
    postSwap(['reason' => null])->assertStatus(422);
});

it('records the swap, tells the leaving rider after the undo window, and charges nobody', function () {
    $response = postSwap()
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'SCHEDULED')
        ->assertJsonPath('data.out.firstName', 'Sara')
        ->assertJsonMissingPath('data.reason');

    $push = OutboxEvent::query()->where('dedupe_key', 'seat_swapped_out:'.$response->json('data.id'))->sole();

    expect($push->payload['notificationType'])->toBe(NotificationType::SeatSwappedOut->value)
        ->and($push->available_at->isFuture())->toBeTrue()
        ->and($response->json('meta.undo.token'))->toBeString()
        ->and(DebtEntry::query()->count())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0);
});

it('undoes a swap: nobody is told and nothing is applied', function () {
    $response = postSwap()->assertStatus(201);

    test()->flushHeaders()->withToken($this->driverToken)->postJson('/api/v1/undo/'.$response->json('meta.undo.token'))->assertOk();

    expect(CommuteSwap::query()->sole()->status)->toBe(CommuteSwapStatus::Undone)
        ->and(OutboxEvent::query()->where('dedupe_key', 'seat_swapped_out:'.$response->json('data.id'))->exists())->toBeFalse();

    test()->travel(3)->days();
    test()->artisan('swaps:apply-due')->assertExitCode(0);

    expect(Booking::query()->where('passenger_user_id', $this->sara->id)->where('status', BookingStatus::Confirmed->value)->count())
        ->toBe($this->tuesdays->count());
});

it('applies on its date: frees her Tuesdays, offers them to the chosen rider first, then to everyone', function () {
    postSwap()->assertStatus(201);

    test()->artisan('swaps:apply-due')->assertExitCode(0);
    expect(CommuteSwap::query()->sole()->status)->toBe(CommuteSwapStatus::Scheduled);

    CommuteSwap::query()->update(['applies_at' => now()->subMinute()]);
    test()->artisan('swaps:apply-due')->assertExitCode(0);

    expect(CommuteSwap::query()->sole()->status)->toBe(CommuteSwapStatus::Applied)
        ->and(Booking::query()->where('passenger_user_id', $this->sara->id)->pluck('status')->unique()->all())->toBe([BookingStatus::RemovedBySwap])
        ->and(Booking::query()->where('passenger_user_id', $this->sara->id)->sum('cancellation_fee_piastres'))->toBe(0)
        ->and($this->saraMember->fresh()->committed_days_mask)->toBe(0)
        ->and(SeatOffer::query()->pluck('seat_request_id')->unique()->all())->toBe([$this->hana->id])
        ->and(DebtEntry::query()->count())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0);

    $first = SeatOffer::query()->where('scheduled_trip_id', $this->tuesdays->first()->id)->sole();

    test()->flushHeaders()->withToken($this->hanaToken)->postJson("/api/v1/seat-offers/{$first->id}/decline")->assertOk();

    expect(SeatOffer::query()->where('seat_request_id', $this->nadia->id)->where('status', SeatOfferStatus::Open->value)->count())->toBe(1);
});

it('books every Tuesday for the chosen rider who takes it', function () {
    $swap = postSwap()->assertStatus(201)->json('data.id');

    config(['rafeeq.testing.api' => true]);
    test()->travel(11)->seconds();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/swaps/{$swap}/age")
        ->assertOk()
        ->assertJsonPath('data.status', 'APPLIED');

    $offer = SeatOffer::query()->where('seat_request_id', $this->hana->id)->orderBy('scheduled_trip_id')->first();

    test()->flushHeaders()->withToken($this->hanaToken)->postJson("/api/v1/seat-offers/{$offer->id}/accept")->assertOk();

    expect(Booking::query()->where('passenger_user_id', $this->hana->passenger_user_id)->where('status', BookingStatus::Confirmed->value)->count())
        ->toBe($this->tuesdays->count())
        ->and(OutboxEvent::query()->where('dedupe_key', 'like', 'swap_offer_taken:%')->count())->toBe(1);
});

it('no longer serves the replacement offer', function () {
    $booking = Booking::query()->where('passenger_user_id', $this->sara->id)->first();

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/bookings/{$booking->id}/replacement-offer", ['seatRequestId' => $this->hana->id])
        ->assertNotFound();
});

it('moves an owed ride off her swapped-out booking', function () {
    $ride = UnpaidRide::factory()->create(['booking_id' => Booking::query()->where('passenger_user_id', $this->sara->id)->orderBy('id')->value('id')]);
    OwedRides::refresh((string) $this->sara->id, (string) $this->driver->id);

    expect($ride->fresh()->settle_booking_id)->not->toBeNull();

    postSwap()->assertStatus(201);
    CommuteSwap::query()->update(['applies_at' => now()->subMinute()]);
    test()->artisan('swaps:apply-due')->assertExitCode(0);

    expect($ride->fresh()->settle_booking_id)->toBeNull()
        ->and($ride->fresh()->status)->toBe(UnpaidRideStatus::Open)
        ->and((int) Booking::query()->where('passenger_user_id', $this->sara->id)->sum('owed_rides_piastres'))->toBe(0);
});

it('frees her seat once when she cancels it while the swap applies', function () {
    postSwap()->assertStatus(201);
    CommuteSwap::query()->update(['applies_at' => now()->subMinute()]);

    $first = Booking::query()->where('passenger_user_id', $this->sara->id)->orderBy('scheduled_trip_id')->firstOrFail();
    $trip = ScheduledTrip::query()->findOrFail($first->scheduled_trip_id);
    $cancelled = false;

    DB::listen(function ($query) use (&$cancelled, $first, $trip): void {
        if ($cancelled || ! str_contains($query->sql, 'scheduled_trips') || ! str_contains($query->sql, 'for update')) {
            return;
        }

        $cancelled = true;
        Booking::query()->whereKey($first->id)->update(['status' => BookingStatus::CancelledByPassenger->value]);
        ScheduledTrip::query()->whereKey($trip->id)->decrement('seats_taken');
    });

    test()->artisan('swaps:apply-due')->assertExitCode(0);

    expect($cancelled)->toBeTrue()
        ->and($trip->refresh()->seats_taken)->toBe($trip->seats_total - 1)
        ->and($first->refresh()->status)->toBe(BookingStatus::CancelledByPassenger);
});
