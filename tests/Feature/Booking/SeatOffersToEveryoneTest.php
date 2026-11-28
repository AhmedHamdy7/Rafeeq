<?php

use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tuesdays = ScheduledTrip::query()
        ->where('commute_offer_id', $this->commuteId)
        ->where('departure_at', '>', now()->addDay())
        ->orderBy('trip_date')
        ->get()
        ->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === Weekday::Tue)
        ->values();

    $this->sunday = ScheduledTrip::query()
        ->where('commute_offer_id', $this->commuteId)
        ->where('departure_at', '>', now()->addDay())
        ->orderBy('trip_date')
        ->get()
        ->first(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === Weekday::Sun);

    ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->update(['seats_taken' => 2]);
});

/**
 * @return array{token: string, user: User, request: SeatRequest}
 */
function waitingRider(string $phone, string $commuteId, int $daysMask, SeatRequestCommitment $commitment = SeatRequestCommitment::EveryWeek): array
{
    $token = verifiedPassenger($phone, device: 'pax-'.$phone);
    $user = User::query()->where('phone_e164', '+2'.$phone)->sole();

    $request = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => $user->id,
        'commute_offer_id' => $commuteId,
        'commitment' => $commitment,
        'requested_days_mask' => $daysMask,
        'responded_at' => now(),
    ]);

    return ['token' => $token, 'user' => $user, 'request' => $request];
}

function seatOffered(Collection $trips, SeatOfferScope $scope, ?SeatRequest $headStart = null): string
{
    return app(OfferSeatToWaitlistAction::class)->forWeekday($trips, $scope, 1, $headStart);
}

it('offers a freed seat to everyone waiting on that weekday, and nobody else', function () {
    $tuesdayOnly = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $sundayOnly = waitingRider('01111111112', $this->commuteId, DaysMask::SUNDAY);
    $both = waitingRider('01111111113', $this->commuteId, DaysMask::SUNDAY | DaysMask::TUESDAY);

    $offered = app(OfferSeatToWaitlistAction::class)->forTrip($this->tuesdays->first(), 1);

    expect($offered)->toBe(2)
        ->and(SeatOffer::query()->pluck('seat_request_id')->sort()->values()->all())
        ->toBe(collect([$tuesdayOnly['request']->id, $both['request']->id])->sort()->values()->all())
        ->and(SeatOffer::query()->pluck('scope')->unique()->all())->toBe([SeatOfferScope::OneDate]);
});

it('gives the seat to the first to take it, and tells the second taken_by_other', function () {
    $first = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $second = waitingRider('01111111112', $this->commuteId, DaysMask::TUESDAY);

    app(OfferSeatToWaitlistAction::class)->forTrip($this->tuesdays->first(), 1);

    $hers = SeatOffer::query()->where('seat_request_id', $first['request']->id)->sole();
    $theirs = SeatOffer::query()->where('seat_request_id', $second['request']->id)->sole();

    test()->flushHeaders()->withToken($second['token'])->postJson("/api/v1/seat-offers/{$theirs->id}/accept")->assertOk();

    test()->flushHeaders()->withToken($first['token'])->postJson("/api/v1/seat-offers/{$hers->id}/accept")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'SEAT_OFFER_CLOSED')
        ->assertJsonPath('error.fields.status.0', 'taken_by_other');

    expect(Booking::query()->where('scheduled_trip_id', $this->tuesdays->first()->id)->where('status', BookingStatus::Confirmed->value)->pluck('passenger_user_id')->all())
        ->toBe([$second['user']->id]);
});

it('offers a weekly weekday as one row per date, and taking it books every Tuesday', function () {
    $hana = waitingRider('01111111111', $this->commuteId, DaysMask::SUNDAY | DaysMask::TUESDAY);

    $release = seatOffered($this->tuesdays, SeatOfferScope::EveryWeekday);

    $rows = SeatOffer::query()->where('release_event_id', $release)->get();

    expect($rows)->toHaveCount($this->tuesdays->count())
        ->and($rows->pluck('scope')->unique()->all())->toBe([SeatOfferScope::EveryWeekday])
        ->and($rows->pluck('weekday')->unique()->all())->toBe([Weekday::Tue])
        ->and($rows->first()->from_date->toDateString())->toBe($this->tuesdays->first()->trip_date->toDateString());

    test()->flushHeaders()->withToken($hana['token'])->postJson("/api/v1/seat-offers/{$rows->first()->id}/accept")
        ->assertOk()
        ->assertJsonCount($this->tuesdays->count(), 'meta.offers');

    $booked = Booking::query()->where('passenger_user_id', $hana['user']->id)->where('status', BookingStatus::Confirmed->value)->pluck('scheduled_trip_id')->sort()->values()->all();

    expect($booked)->toBe($this->tuesdays->pluck('id')->sort()->values()->all())
        ->and(GroupMember::query()->where('user_id', $hana['user']->id)->sole()->committed_days_mask)->toBe(DaysMask::TUESDAY)
        ->and(WaitingList::weekdays($hana['request']->fresh()))->toBe([Weekday::Sun]);
});

it('wins or loses each weekday on its own in a group accept', function () {
    $hana = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $release = seatOffered($this->tuesdays, SeatOfferScope::EveryWeekday);

    $full = $this->tuesdays->last();
    $full->forceFill(['seats_taken' => $full->seats_total])->save();

    $response = test()->flushHeaders()->withToken($hana['token'])->postJson("/api/v1/seat-offers/groups/{$release}/accept")->assertOk();

    $statuses = collect($response->json('meta.offers'))->pluck('status', 'offerId');
    $lost = SeatOffer::query()->where('release_event_id', $release)->where('scheduled_trip_id', $full->id)->sole();

    expect($statuses[$lost->id])->toBe('TAKEN_BY_OTHER')
        ->and($statuses->filter(fn ($status) => $status === 'ACCEPTED'))->toHaveCount($this->tuesdays->count() - 1);
});

it('keeps a one-date seat to that date and keeps her on the weekly list', function () {
    $hana = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);

    app(OfferSeatToWaitlistAction::class)->forTrip($this->tuesdays->first(), 1);

    $offer = SeatOffer::query()->sole();

    test()->flushHeaders()->withToken($hana['token'])->postJson("/api/v1/seat-offers/{$offer->id}/accept")->assertOk();

    expect(WaitingList::weekdays($hana['request']->fresh()))->toBe([Weekday::Tue])
        ->and(GroupMember::query()->where('user_id', $hana['user']->id)->sole()->committed_days_mask)->toBeNull();
});

it('gives a swap head start to the chosen rider alone, then to everyone after she declines', function () {
    $chosen = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $other = waitingRider('01111111112', $this->commuteId, DaysMask::TUESDAY);

    $release = seatOffered($this->tuesdays->take(1), SeatOfferScope::EveryWeekday, $chosen['request']);

    $head = SeatOffer::query()->where('release_event_id', $release)->sole();

    expect($head->seat_request_id)->toBe($chosen['request']->id)
        ->and($head->hasHeadStart())->toBeTrue();

    test()->flushHeaders()->withToken($chosen['token'])->getJson("/api/v1/seat-offers/{$head->id}")
        ->assertOk()
        ->assertJsonPath('data.firstToTake', false)
        ->assertJsonPath('data.card.tag', 'NEEDS_YOU');

    test()->flushHeaders()->withToken($chosen['token'])->postJson("/api/v1/seat-offers/{$head->id}/decline")->assertOk();

    expect(SeatOffer::query()->where('release_event_id', $release)->where('seat_request_id', $other['request']->id)->sole()->status)->toBe(SeatOfferStatus::Open)
        ->and($head->fresh()->widened_at)->not->toBeNull();
});

it('widens a head start nobody answered after the wait, through the sweep, once', function () {
    $chosen = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $other = waitingRider('01111111112', $this->commuteId, DaysMask::TUESDAY);

    $release = seatOffered($this->tuesdays->take(1), SeatOfferScope::EveryWeekday, $chosen['request']);

    test()->artisan('swaps:widen-offers')->assertExitCode(0);
    expect(SeatOffer::query()->where('release_event_id', $release)->count())->toBe(1);

    test()->travel(61)->minutes();

    test()->artisan('swaps:widen-offers')->assertExitCode(0);
    test()->artisan('swaps:widen-offers')->assertExitCode(0);

    expect(SeatOffer::query()->where('release_event_id', $release)->pluck('seat_request_id')->sort()->values()->all())
        ->toBe(collect([$chosen['request']->id, $other['request']->id])->sort()->values()->all())
        ->and(OutboxEvent::query()->where('dedupe_key', "seat_offered:{$release}:{$other['request']->id}")->count())->toBe(1);
});

it('ends a head start 12 hours before the ride', function () {
    $chosen = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $trip = $this->tuesdays->first();
    $trip->forceFill(['departure_at' => now()->addHours(12)->addMinutes(20)])->save();

    $release = seatOffered(collect([$trip]), SeatOfferScope::EveryWeekday, $chosen['request']);

    expect(SeatOffer::query()->where('release_event_id', $release)->sole()->head_start_until->timestamp)
        ->toBe(now()->addMinutes(20)->timestamp);
});

it('ends a head start on the testing call', function () {
    $chosen = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);
    $other = waitingRider('01111111112', $this->commuteId, DaysMask::TUESDAY);

    $release = seatOffered($this->tuesdays->take(1), SeatOfferScope::EveryWeekday, $chosen['request']);
    $head = SeatOffer::query()->where('release_event_id', $release)->sole();

    config(['rafeeq.testing.api' => true]);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/seat-offers/{$head->id}/widen-now")
        ->assertOk()
        ->assertJsonPath('data.firstToTake', true);

    expect(SeatOffer::query()->where('seat_request_id', $other['request']->id)->exists())->toBeTrue();
});

it('tells the driver when the chosen rider takes a swap seat', function () {
    $chosen = waitingRider('01111111111', $this->commuteId, DaysMask::TUESDAY);

    $release = seatOffered($this->tuesdays->take(1), SeatOfferScope::EveryWeekday, $chosen['request']);
    $head = SeatOffer::query()->where('release_event_id', $release)->sole();

    test()->flushHeaders()->withToken($chosen['token'])->postJson("/api/v1/seat-offers/{$head->id}/accept")->assertOk();

    expect(OutboxEvent::query()->where('dedupe_key', "swap_offer_taken:{$release}")->sole()->payload['notificationType'])
        ->toBe(NotificationType::SwapOfferTaken->value);
});
