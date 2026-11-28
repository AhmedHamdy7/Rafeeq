<?php

use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Group\Actions\AddMemberToGroupAction;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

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

    $sara = User::factory()->woman()->create(['public_first_name' => 'Sara']);
    $saraRequest = SeatRequest::factory()->approved()->create([
        'passenger_user_id' => $sara->id,
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY,
    ]);
    $this->saraMember = app(AddMemberToGroupAction::class)->execute($saraRequest, CommuteOffer::query()->findOrFail($this->commuteId));

    foreach ($this->tuesdays as $trip) {
        Booking::factory()->create([
            'scheduled_trip_id' => $trip->id,
            'passenger_user_id' => $sara->id,
            'driver_profile_id' => $this->driver->id,
            'seat_request_id' => $saraRequest->id,
            'status' => BookingStatus::Confirmed,
            'pickup_label' => 'Rehab Gate 2',
        ]);
    }

    $this->nadia = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => User::factory()->woman()->create(['public_first_name' => 'Nadia'])->id,
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY,
        'responded_at' => now()->subDays(10),
    ]);

    $this->hana = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => User::factory()->woman()->create(['public_first_name' => 'Hana'])->id,
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY | DaysMask::SUNDAY,
        'responded_at' => now()->subDays(3),
    ]);
});

function tuesdayOf(array $days): array
{
    return collect($days)->firstWhere('weekday', 'tue');
}

it('lists the waiting list by weekday, booked riders and waiting riders in join order', function () {
    $days = test()->withToken($this->driverToken)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/by-day")
        ->assertOk()
        ->json('data');

    $tuesday = tuesdayOf($days);

    expect(collect($days)->pluck('weekday')->all())->toContain('sun', 'tue')
        ->and(array_keys($tuesday))->toBe(['weekday', 'seatsTaken', 'seatsTotal', 'booked', 'waiting'])
        ->and($tuesday['booked'][0])->toMatchArray([
            'membershipId' => $this->saraMember->id,
            'firstName' => 'Sara',
            'pickupLabel' => 'Rehab Gate 2',
        ])
        ->and($tuesday['booked'][0]['note']['kind'])->toBe('since')
        ->and(collect($tuesday['waiting'])->pluck('firstName')->all())->toBe(['Nadia', 'Hana'])
        ->and(array_keys($tuesday['waiting'][0]))->toBe(['seatRequestId', 'firstName', 'joinedAt', 'rating', 'bookedDays', 'offer'])
        ->and($tuesday['waiting'][0]['offer'])->toBeNull()
        ->and(collect(collect($days)->firstWhere('weekday', 'sun')['waiting'])->pluck('firstName')->all())->toBe(['Hana']);
});

it('shows a swap head start as an offer that is not first to take', function () {
    app(OfferSeatToWaitlistAction::class)->forWeekday($this->tuesdays->take(1), SeatOfferScope::EveryWeekday, 1, $this->hana->load('waitlistEntries'));

    $hana = collect(tuesdayOf(test()->withToken($this->driverToken)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/by-day")->json('data'))['waiting'])
        ->firstWhere('firstName', 'Hana');

    expect($hana['offer'])->toBe([
        'status' => 'OFFERED',
        'date' => $this->tuesdays->first()->trip_date->toDateString(),
        'firstToTake' => false,
    ]);
});

it('reads the list within the query budget', function () {
    test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/by-day")->assertOk();

    $queries = QueryBudget::aggregateQueries(QueryBudget::capture(
        fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/by-day")->assertOk()
    ));

    expect(count($queries))->toBeLessThanOrEqual(AGGREGATE_QUERY_BUDGET, implode("\n", array_column($queries, 'sql')));
});

it('answers 404 for a trip that is not his', function () {
    $other = verifiedPassenger('01112223399', device: 'pax-9');

    test()->flushHeaders()->withToken($other)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/by-day")->assertNotFound();
    test()->flushHeaders()->withToken($other)->deleteJson("/api/v1/driver/waitlist/{$this->nadia->id}")->assertNotFound();
});

it('removes a rider from the list, tells her after the undo window, and undoes it', function () {
    $undo = test()->withToken($this->driverToken)->deleteJson("/api/v1/driver/waitlist/{$this->nadia->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'REJECTED')
        ->assertJsonPath('data.waitingWeekdays', [])
        ->json('meta.undo');

    $push = OutboxEvent::query()->where('dedupe_key', 'like', "removed_from_waitlist:{$this->nadia->id}:%")->sole();

    expect($push->payload['notificationType'])->toBe(NotificationType::RemovedFromWaitlist->value)
        ->and($push->available_at->isFuture())->toBeTrue();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertOk();

    $nadia = $this->nadia->fresh();

    expect($nadia->status)->toBe(SeatRequestStatus::Waitlisted)
        ->and(WaitingList::weekdays($nadia))->toBe([Weekday::Tue])
        ->and(OutboxEvent::query()->whereKey($push->id)->exists())->toBeFalse();

    $tuesday = tuesdayOf(test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/by-day")->json('data'));

    expect(collect($tuesday['waiting'])->pluck('firstName')->all())->toBe(['Nadia', 'Hana']);
});

it('keeps a booked rider booked when she is removed from another weekday', function () {
    $this->hana->forceFill(['status' => SeatRequestStatus::Approved->value])->save();

    test()->withToken($this->driverToken)->deleteJson("/api/v1/driver/waitlist/{$this->hana->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED');

    expect(GroupMember::query()->whereKey($this->saraMember->id)->exists())->toBeTrue();
});

it('no longer serves the old waiting-list endpoints', function () {
    test()->withToken($this->driverToken)->getJson('/api/v1/driver/waitlist')->assertNotFound();
    test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist")->assertNotFound();
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/commutes/{$this->commuteId}/waitlist/offers", ['all' => true])->assertNotFound();
});

it('withdraws a swap head start and offers the seat to everyone waiting', function () {
    app(OfferSeatToWaitlistAction::class)->forWeekday($this->tuesdays->take(1), SeatOfferScope::EveryWeekday, 1, $this->hana->load('waitlistEntries'));

    $head = SeatOffer::query()->where('seat_request_id', $this->hana->id)->sole();

    test()->withToken($this->driverToken)->deleteJson("/api/v1/driver/seat-offers/{$head->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'WITHDRAWN');

    expect(SeatOffer::query()->where('seat_request_id', $this->nadia->id)->sole()->status)->toBe(SeatOfferStatus::Open);
});
