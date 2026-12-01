<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\MatchNotification;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\TripSession;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

/**
 * Every state of the passenger's Home card (F3P-01 → F3P-11) and the strips under it (HOME-1 →
 * HOME-10).
 *
 * 🔴 What these guard is that the SERVER names the state. Each test drives the real run — start,
 * arrive, board, finish, cancel, leave — through the endpoints a driver and a passenger use, and
 * then reads `phase` back, so a change to how any of those is recorded breaks a test here instead
 * of a card in somebody's hand at a bus stop.
 */
beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail()->id;

    $this->paxToken = verifiedPassenger('01223339999', device: 'pax-2');

    $this->bookingId = approveSeat(
        $this->driverToken,
        requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])
            ->assertStatus(201)->json('data.id'),
    );

    $this->pax = User::query()->where('phone_e164', '+201223339999')->sole();
});

/**
 * Screen 9's card, read as the passenger. `flushHeaders` because the driver's token is the other
 * default header in this file, and the card must be hers.
 *
 * @return array<string, mixed>|null
 */
function homeCard(string $token): ?array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/home')->assertOk()->json('data.nextJourney');
}

function homeAs(string $token): array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/home')->assertOk()->json('data');
}

function asHomeDriver(string $token, string $method, string $uri, array $body = [])
{
    return test()->flushHeaders()->withToken($token)->json($method, $uri, $body);
}

/*
|--------------------------------------------------------------------------
| Before the day — F3P-02 / F3P-03
|--------------------------------------------------------------------------
*/

it('names a confirmed journey that has not started as scheduled, with its days, pickup and drop-off', function () {
    $card = homeCard($this->paxToken);
    $booking = Booking::query()->findOrFail($this->bookingId);
    $trip = ScheduledTrip::query()->findOrFail($this->tripId);

    expect($card['phase'])->toBe('scheduled')
        // Additive: the old fields are all still there and still mean the same.
        ->and($card['status'])->toBe('CONFIRMED')
        ->and($card['meetingPoint'])->not->toBeNull()
        ->and($card['daysMask'])->toBeGreaterThan(0)
        // "Your agreed pickup · <label> · 07:05" — the place as meetingPoint, and a time of its own.
        ->and($card['pickup']['label'])->toBe($card['meetingPoint']['label'])
        ->and($card['pickup']['lat'])->toBe((float) $card['meetingPoint']['lat'])
        ->and($card['pickup']['isExact'])->toBeTrue()
        ->and($card['pickup']['at'])->not->toBeNull()
        // Never before the car leaves: the pickup is the departure plus the drive to her.
        ->and(strtotime($card['pickup']['at']))->toBeGreaterThanOrEqual(strtotime($card['departureAt']))
        ->and($card['pickup']['local'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and($card['dropoff']['label'])->not->toBeNull()
        ->and($card['dropoff']['promisedArrivalAt'])->toBe($trip->promised_arrival_at?->toIso8601String())
        ->and($card['live'])->toBeNull()
        ->and($card['canLeaveWithoutFee'])->toBeFalse()
        ->and($card['endedAt'])->toBeNull()
        ->and($card['alternatives'])->toBe([])
        ->and($card['completedAt'])->toBeNull()
        ->and($card['canRate'])->toBeFalse()
        ->and($booking->status)->toBe(BookingStatus::Confirmed);
});

dataset('ride moments', [
    'not set off' => [fn () => runLeavingIn(test()->tripId, -6), 'driver_running_late'],
    'on the way' => [fn () => underway(test()->driverToken, test()->tripId), 'driver_on_the_way'],
    'waiting at her stop' => [function (): void {
        underway(test()->driverToken, test()->tripId);
        asHomeDriver(test()->driverToken, 'POST', '/api/v1/trips/'.test()->tripId.'/wait-timers', [
            'bookingId' => test()->bookingId, ...atPickupOf(test()->bookingId),
        ])->assertStatus(201);
    }, 'driver_waiting'],
]);

it('gives one card for a ride on Home, the booking and Activity', function (Closure $arrange, string $reason) {
    $second = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->skip(1)->firstOrFail();
    $secondBookingId = Booking::factory()->create([
        'scheduled_trip_id' => $second->id,
        'passenger_user_id' => $this->pax->id,
        'driver_profile_id' => Booking::query()->findOrFail($this->bookingId)->driver_profile_id,
        'status' => BookingStatus::Confirmed,
    ])->id;

    foreach ([$this->bookingId, $secondBookingId] as $id) {
        Notification::factory()->create(['user_id' => $this->pax->id, 'channel' => 'in_app', 'type' => 'booking_cancelled', 'data' => ['bookingId' => $id]]);
    }

    $arrange();

    $home = homeAs($this->paxToken);
    $detail = asHomeDriver($this->paxToken, 'GET', "/api/v1/bookings/{$this->bookingId}")->assertOk()->json('data.card');
    $activity = collect(asHomeDriver($this->paxToken, 'GET', '/api/v1/notifications?perPage=50')->assertOk()->json('data'))
        ->first(fn (array $row): bool => ($row['target']['id'] ?? null) === $this->bookingId && $row['type'] === 'booking_cancelled');

    expect($home['nextJourney']['card']['reason'])->toBe($reason)
        ->and($detail)->toBe($home['nextJourney']['card'])
        ->and($activity['target']['card'])->toBe($home['nextJourney']['card']);
})->with('ride moments');

/**
 * 🔴 The card's 07:05 and the grace clock's 07:05 are one number. If they drifted, she would be
 * charged for lateness against a time she was never shown.
 */
it('shows the same pickup time the arrival grace is counted from', function () {
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();

    $card = homeCard($this->paxToken);

    $timer = asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", [
        'bookingId' => $this->bookingId, ...atPickupOf($this->bookingId),
    ])->assertStatus(201)->json('data');

    // The car is early (departure is ten minutes off), so her grace waits for her pickup time —
    // the very one the card showed.
    expect(strtotime($timer['graceStartsAt']))->toBe(strtotime($card['pickup']['at']));
});

/*
|--------------------------------------------------------------------------
| On the day — F3P-04 → F3P-07
|--------------------------------------------------------------------------
*/

it('says the driver is delayed once departure passes without the run starting, and opens the no-fee exit', function () {
    runLeavingIn($this->tripId, -5);

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('driver_delayed')
        ->and($card['tripId'])->toBe($this->tripId)
        // 🔴 The same finding the exit endpoint makes, so the button is never refused.
        ->and($card['canLeaveWithoutFee'])->toBeTrue()
        ->and($card['live'])->toBeNull();
});

it('keeps the no-fee exit closed while the driver is still on time', function () {
    runLeavingIn($this->tripId, 30);

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('scheduled')
        ->and($card['canLeaveWithoutFee'])->toBeFalse();

    // And the endpoint agrees: refused, with the reason the card would give.
    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/exit-without-fee")
        ->assertStatus(409);
});

it('follows the car from setting off, to her kerb, to on board', function () {
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();

    $enRoute = homeCard($this->paxToken);

    expect($enRoute['phase'])->toBe('driver_en_route')
        ->and($enRoute['live'])->toHaveKeys(['pickupEtaAt', 'arrivalEtaAt', 'progressPercent', 'driverArrivedAt', 'boardedAt'])
        ->and($enRoute['live']['driverArrivedAt'])->toBeNull()
        ->and($enRoute['live']['boardedAt'])->toBeNull()
        ->and($enRoute['live']['arrivalEtaAt'])->toBeNull()
        ->and($enRoute['canLeaveWithoutFee'])->toBeFalse();

    if ($enRoute['live']['pickupEtaAt'] !== null) {
        // Never in the past, and the bar never claims an arrival nothing recorded.
        expect(strtotime($enRoute['live']['pickupEtaAt']))->toBeGreaterThanOrEqual(now()->subSecond()->getTimestamp())
            ->and($enRoute['live']['progressPercent'])->toBeLessThanOrEqual(99);
    }

    // The driver's GPS-checked "I've arrived" (TRIP-10).
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", [
        'bookingId' => $this->bookingId, ...atPickupOf($this->bookingId),
    ])->assertStatus(201);

    $arrived = homeCard($this->paxToken);

    expect($arrived['phase'])->toBe('driver_arrived')
        ->and($arrived['live']['driverArrivedAt'])->not->toBeNull()
        ->and($arrived['live']['progressPercent'])->toBe(100);

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $aboard = homeCard($this->paxToken);

    expect($aboard['phase'])->toBe('on_board')
        ->and($aboard['live']['boardedAt'])->not->toBeNull()
        ->and($aboard['live']['pickupEtaAt'])->toBeNull()
        // She is in the car: leaving "without a fee" is not what this button means any more.
        ->and($aboard['canLeaveWithoutFee'])->toBeFalse();
});

it('fills the live fields like the location call does, and says when the car passed her stop', function () {
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();

    $start = Polyline::decode(CommuteOffer::query()->whereKey($this->commuteId)->value('route_polyline'))[0];
    reportPosition($this->driverToken, $this->tripId, [position($start->lat, $start->lng)])->assertOk();

    $location = test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/trips/{$this->tripId}/location")->assertOk()->json('data');
    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('driver_en_route')
        ->and($card['live']['stopsBeforeYou'])->toBe($location['stopsBeforeYou'])
        ->and($card['live']['stopsBeforeYou'])->not->toBeNull()
        ->and($card['live']['pickupEtaAt'])->not->toBeNull()
        ->and($card['live']['progressPercent'])->not->toBeNull()
        ->and($card['driverDelay'])->toBeNull();

    $booking = Booking::query()->whereKey($this->bookingId)->sole();
    reportPosition($this->driverToken, $this->tripId, [position((float) $booking->dropoff_lat, (float) $booking->dropoff_lng, 1)])->assertOk();

    $passed = homeCard($this->paxToken);

    expect($passed['driverDelay'])->toBe('passed_your_stop')
        ->and($passed['canLeaveWithoutFee'])->toBeTrue();
});

it('tells her when her five minutes end, counted from the later of the arrival and her pickup time', function () {
    config(['rafeeq.testing.api' => true]);
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
    $timer = asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", [
        'bookingId' => $this->bookingId, ...atPickupOf($this->bookingId),
    ])->assertStatus(201)->json('data');

    $live = homeCard($this->paxToken)['live'];

    expect($live['graceEndsAt'])->toBe($timer['expiresAt'])
        ->and($live['graceStartsAt'])->toBe($timer['graceStartsAt'])
        ->and(strtotime($live['graceStartsAt']))->toBeGreaterThanOrEqual(strtotime($live['driverArrivedAt']));

    $location = test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/trips/{$this->tripId}/location")->assertOk();
    expect($location->json('data.graceEndsAt'))->toBe($timer['expiresAt']);

    asHomeDriver($this->driverToken, 'POST', "/api/v1/testing/trips/{$this->tripId}/wait-timers/expire", ['bookingId' => $this->bookingId])->assertOk();

    expect(strtotime(homeCard($this->paxToken)['live']['graceEndsAt']))->toBeLessThan(now()->getTimestamp())
        ->and(strtotime(test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/trips/{$this->tripId}/location")->json('data.graceEndsAt')))->toBeLessThan(now()->getTimestamp());
});

/*
|--------------------------------------------------------------------------
| After it ended — F3P-08 → F3P-11 (HOME-1, HOME-6, HOME-7)
|--------------------------------------------------------------------------
*/

it('keeps showing a journey she left because the driver was late, with no fee and alternatives', function () {
    runLeavingIn($this->tripId, -5);

    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/exit-without-fee")->assertOk();

    $card = homeCard($this->paxToken);

    expect($card['id'])->toBe($this->bookingId)
        ->and($card['phase'])->toBe('exited')
        ->and($card['status'])->toBe('EXITED_DUE_TO_DRIVER_DELAY')
        ->and($card['endedAt'])->not->toBeNull()
        ->and($card['cancellationFeePiastres'])->toBe(0)
        ->and($card['alternatives'])->toBeArray()
        ->and(count($card['alternatives']))->toBeLessThanOrEqual(2)
        ->and($card['canLeaveWithoutFee'])->toBeFalse();

    foreach ($card['alternatives'] as $alternative) {
        expect(array_keys($alternative))->toEqualCanonicalizing([
            'commuteId', 'tripId', 'departureAt', 'departureLocal', 'originLabel', 'destinationLabel',
            'seatsAvailable', 'driver',
        ])->and(array_keys($alternative['driver']))->toBe(['publicFirstName']);
    }

    $listed = asHomeDriver($this->paxToken, 'GET', "/api/v1/bookings/{$this->bookingId}/alternatives")->assertOk()->json('meta.matched');

    expect($card['alternativesCount'])->toBe($listed);
});

it('shows a day the driver cancelled until she has seen it', function () {
    runLeavingIn($this->tripId, 120);

    cancelTripDay($this->driverToken, $this->tripId)->assertOk();

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('cancelled_by_driver')
        ->and($card['endedAt'])->not->toBeNull()
        ->and($card['cancellationFeePiastres'])->toBe(0)
        ->and($card['alternatives'])->toBeArray()
        ->and($card['isSeen'])->toBeFalse();

    $yesterday = now()->subDay();
    ScheduledTrip::query()->whereKey($this->tripId)->update(['departure_at' => $yesterday, 'departure_local' => $yesterday]);

    expect(homeCard($this->paxToken)['phase'])->toBe('cancelled_by_driver');

    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")
        ->assertOk()
        ->assertJsonPath('data.outcomeSeenAt', fn ($at) => $at !== null);

    expect(homeCard($this->paxToken))->toBeNull();
});

it('shows a day the driver cancelled days ahead until she has seen it', function () {
    runLeavingIn($this->tripId, 60 * 24 * 5, dayOffset: 60);

    cancelTripDay($this->driverToken, $this->tripId)->assertOk();

    expect(homeCard($this->paxToken)['phase'])->toBe('cancelled_by_driver');

    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")->assertOk();

    expect(homeCard($this->paxToken))->toBeNull();
});

it('drops an ended journey she never saw after seven days', function () {
    runLeavingIn($this->tripId, 120);

    cancelTripDay($this->driverToken, $this->tripId)->assertOk();

    $eightDaysAgo = now()->subDays(8);
    ScheduledTrip::query()->whereKey($this->tripId)->update(['departure_at' => $eightDaysAgo, 'departure_local' => $eightDaysAgo]);

    expect(homeCard($this->paxToken))->toBeNull();
});

it('stamps a day the driver cancelled more than a day ago as seen and moves on', function () {
    runLeavingIn($this->tripId, 120);

    cancelTripDay($this->driverToken, $this->tripId)->assertOk();

    Booking::query()->whereKey($this->bookingId)->update(['cancelled_at' => now()->subHours(30)]);

    expect(homeCard($this->paxToken))->toBeNull()
        ->and(Booking::query()->whereKey($this->bookingId)->value('outcome_seen_at'))->not->toBeNull();

    $past = asHomeDriver($this->paxToken, 'GET', '/api/v1/my-bookings?scope=past')->assertOk()->json('data');

    expect(collect($past)->pluck('id')->all())->toContain($this->bookingId);
});

it('returns only the newest ended journey and stamps the older one', function () {
    runLeavingIn($this->tripId, 120);

    cancelTripDay($this->driverToken, $this->tripId)->assertOk();

    $otherTrip = ScheduledTrip::query()->whereKeyNot($this->tripId)->orderBy('trip_date')->firstOrFail();
    $older = Booking::query()->whereKey($this->bookingId)->sole()->replicate();
    $older->offsetUnset('live_booking_key');
    $older->scheduled_trip_id = $otherTrip->id;
    $older->cancelled_at = now()->subDays(2);
    $older->save();

    Booking::query()->whereKey($this->bookingId)->update(['cancelled_at' => now()->subHours(3)]);

    expect(homeCard($this->paxToken)['id'])->toBe($this->bookingId)
        ->and(Booking::query()->whereKey($older->id)->value('outcome_seen_at'))->not->toBeNull()
        ->and(Booking::query()->whereKey($this->bookingId)->value('outcome_seen_at'))->toBeNull();

    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")->assertOk();

    expect(homeCard($this->paxToken))->toBeNull();
});

it('keeps a completed ride older than a day on the card while it can still be rated', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    $at = now()->subHours(30);
    ScheduledTrip::query()->whereKey($this->tripId)->update(['departure_at' => $at, 'departure_local' => $at]);
    TripSession::query()->where('scheduled_trip_id', $this->tripId)->update(['completed_at' => $at]);
    Attendance::query()->where('booking_id', $this->bookingId)->update(['checked_out_at' => $at]);

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('completed')
        ->and($card['canRate'])->toBeTrue();
});

it('marks only her own ended journey as seen', function () {
    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'BOOKING_NOT_ENDED');

    runLeavingIn($this->tripId, 120);
    cancelTripDay($this->driverToken, $this->tripId)->assertOk();

    asHomeDriver($this->driverToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")->assertNotFound();

    $first = asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")
        ->assertOk()->json('data.outcomeSeenAt');

    $this->travel(5)->minutes();

    expect(asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")
        ->assertOk()->json('data.outcomeSeenAt'))->toBe($first);
});

it('names a morning the sweep expired as expired, not as her leaving', function () {
    runLeavingIn($this->tripId, -30);

    // The sweep's own writes (SweepDelayedTripsAction::endSeat), set directly so the test does not
    // depend on the ladder's timings.
    ScheduledTrip::query()->whereKey($this->tripId)->update(['status' => ScheduledTripStatus::Expired->value]);
    Booking::query()->whereKey($this->bookingId)->update([
        'status' => BookingStatus::ExitedDueToDriverDelay->value,
        'cancelled_at' => now(),
        'cancelled_reason' => 'trip_expired',
        'cancellation_fee_piastres' => 0,
    ]);

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('expired')
        ->and($card['endedAt'])->not->toBeNull();
});

it('shows a completed ride until she rates it', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('completed')
        ->and($card['completedAt'])->not->toBeNull()
        ->and($card['canRate'])->toBeTrue()
        ->and($card['live'])->toBeNull();

    rateBooking($this->paxToken, $this->bookingId)->assertStatus(201);

    // Rated, and nothing else booked: the card has nothing left to say.
    expect(homeCard($this->paxToken))->toBeNull();
});

it('lets the next pickup outrank an old ride still waiting for stars', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    // Two days ago — still inside the rating window — and a new seat booked on another day.
    $twoDaysAgo = now()->subDays(2);
    ScheduledTrip::query()->whereKey($this->tripId)->update(['departure_at' => $twoDaysAgo, 'departure_local' => $twoDaysAgo]);

    expect(homeCard($this->paxToken)['phase'])->toBe('completed');

    asHomeDriver($this->paxToken, 'POST', "/api/v1/bookings/{$this->bookingId}/seen")->assertOk();

    // Another driver's commute: one request per commute, and hers on the first is answered.
    fakeOtpSender();
    $otherDriver = approvedDriver(phone: '01223334455', devicePublicId: 'driver-2', seed: 2);
    $otherCommute = readyCommute($otherDriver, Vehicle::query()->where('plate_normalized', 'ABC1236')->sole()->id);
    asHomeDriver($otherDriver, 'POST', "/api/v1/commutes/{$otherCommute}/publish")->assertOk();

    $later = ScheduledTrip::query()
        ->where('commute_offer_id', $otherCommute)
        ->where('departure_at', '>', now())
        ->orderBy('departure_at')
        ->firstOrFail();

    test()->flushHeaders();
    approveSeat($otherDriver, requestSeat($this->paxToken, $otherCommute, ['scheduledTripId' => $later->id])
        ->assertStatus(201)->json('data.id'));

    expect(homeCard($this->paxToken)['tripId'])->toBe($later->id);
});

/*
|--------------------------------------------------------------------------
| Under the card — HOME-8, HOME-9, HOME-10
|--------------------------------------------------------------------------
*/

it('opens only her own matches', function () {
    test()->flushHeaders()->withToken($this->paxToken)
        ->postJson('/api/v1/commute-demands', searchCriteria())->assertStatus(201);

    $match = MatchNotification::query()->create([
        'commute_demand_id' => CommuteDemand::sole()->id,
        'commute_offer_id' => CommuteOffer::factory()->published()->create()->id,
        'score' => 50,
    ]);

    fakeOtpSender();
    $stranger = verifiedPassenger('01112223344', device: 'pax-3');

    test()->flushHeaders()->withToken($stranger)->postJson("/api/v1/matches/{$match->id}/opened")->assertNotFound();

    expect($match->refresh()->clicked_at)->toBeNull();
});

it('carries the unread notification count the inbox reports', function () {
    Notifier::send($this->pax, NotificationType::PassengerExitedDriverDelay, params: ['name' => 'X']);

    $inbox = test()->flushHeaders()->withToken($this->paxToken)
        ->getJson('/api/v1/notifications?perPage=1')->assertOk()->json('meta.unreadCount');

    expect(homeAs($this->paxToken)['unreadNotifications'])->toBe($inbox)
        ->and($inbox)->toBeGreaterThan(0);
});

it('keeps the card on scheduled four minutes after departure, and only then says delayed', function () {
    runLeavingIn($this->tripId, -4);

    expect(homeCard($this->paxToken)['phase'])->toBe('scheduled')
        ->and(homeCard($this->paxToken)['canLeaveWithoutFee'])->toBeFalse();

    runLeavingIn($this->tripId, -5);

    expect(homeCard($this->paxToken)['phase'])->toBe('driver_delayed')
        ->and(homeCard($this->paxToken)['canLeaveWithoutFee'])->toBeTrue();
});

it('says delayed when the car set off but has not reached her five minutes after her pickup time', function () {
    runLeavingIn($this->tripId, -120);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();

    $card = homeCard($this->paxToken);

    expect($card['phase'])->toBe('driver_delayed')
        ->and($card['canLeaveWithoutFee'])->toBeTrue()
        ->and($card['driverDelay'])->toBe('late_for_pickup')
        ->and($card['live'])->not->toBeNull();
});

it('does not put a pending request on the card', function () {
    Booking::query()->whereKey($this->bookingId)->update(['status' => 'pending']);

    expect(homeCard($this->paxToken))->toBeNull();
});

it('carries her own check-in answer and when skipping stops being free', function () {
    runLeavingIn($this->tripId, 900);

    $checkIn = homeCard($this->paxToken)['checkIn'];
    $freeUntil = ScheduledTrip::query()->findOrFail($this->tripId)->departure_at->subHours(12);

    expect($checkIn['answer'])->toBeNull()
        ->and(strtotime($checkIn['freeUntil']))->toBe($freeUntil->getTimestamp())
        ->and($checkIn['canAnswer'])->toBeTrue();

    $bookingId = homeCard($this->paxToken)['id'];

    test()->flushHeaders()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$bookingId}/attendance", ['answer' => 'coming'])
        ->assertSuccessful();

    expect(homeCard($this->paxToken)['checkIn']['answer'])->toBe('coming');

    runLeavingIn($this->tripId, -5);

    expect(homeCard($this->paxToken)['checkIn']['canAnswer'])->toBeFalse();
});

it('tells the driver a seat opened, and that a passenger switched', function () {
    test()->flushHeaders()->withToken($this->paxToken)->patchJson("/api/v1/bookings/{$this->bookingId}/cancel")->assertOk();

    $notices = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.notices');

    expect($notices)->toHaveCount(1)
        ->and($notices[0]['kind'])->toBe('seat_opened')
        ->and($notices[0]['bookingId'])->toBe($this->bookingId)
        ->and($notices[0]['tripId'])->toBe($this->tripId)
        ->and($notices[0]['person']['publicFirstName'])->not->toBeEmpty();

    Booking::query()->whereKey($this->bookingId)->update(['cancelled_reason' => 'voluntary']);

    $notices = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.notices');

    expect($notices[0]['kind'])->toBe('passenger_switched');

    Booking::query()->whereKey($this->bookingId)->update(['cancelled_at' => now()->subDays(2)]);

    expect(test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->json('data.notices'))->toBe([]);
});

it('suggests when the driver should leave, close to departure only', function () {
    $trip = runLeavingIn($this->tripId, 60);
    $trip->forceFill(['promised_arrival_at' => $trip->departure_at->copy()->addHour()])->save();

    $leaveBy = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk()->json('data.nextRun.leaveBy');

    expect($leaveBy)->not->toBeNull()
        ->and($leaveBy['at'])->not->toBeNull()
        ->and($leaveBy['local'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and($leaveBy['lateWarning'])->toBeBool();

    runLeavingIn($this->tripId, 600);

    expect(test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->json('data.nextRun.leaveBy'))->toBeNull();
});

it('shows one card for a commute the driver deleted, and seeing it clears every day of it', function () {
    $recurringToken = verifiedPassenger('01223338888', device: 'pax-9');

    $requestId = requestSeat($recurringToken, $this->commuteId, ['commitment' => 'every_week', 'requestedDaysMask' => DaysMask::weekdaysSunToThu()->value])
        ->assertStatus(201)->json('data.id');

    asHomeDriver($this->driverToken, 'POST', "/api/v1/driver/seat-requests/{$requestId}/approve")->assertStatus(201);

    $userId = User::query()->where('phone_e164', '+201223338888')->sole()->id;
    $days = Booking::query()->where('passenger_user_id', $userId)->count();

    expect($days)->toBeGreaterThan(2);

    asHomeDriver($this->driverToken, 'DELETE', "/api/v1/commutes/{$this->commuteId}")->assertOk();
    passUndoWindow();

    $card = homeCard($recurringToken);
    $first = Booking::query()
        ->where('passenger_user_id', $userId)
        ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
        ->orderBy('scheduled_trips.departure_at')
        ->value('bookings.id');

    expect($card['phase'])->toBe('cancelled_by_driver')
        ->and($card['id'])->toBe($first)
        ->and($card['sameCancellation']['count'])->toBe($days);

    asHomeDriver($recurringToken, 'POST', "/api/v1/bookings/{$card['id']}/seen")->assertOk();

    expect(Booking::query()->where('passenger_user_id', $userId)->whereNull('outcome_seen_at')->count())->toBe(0)
        ->and(homeCard($recurringToken))->toBeNull();
});

it('gives her booking the same live fields as the Home card, from the same code', function () {
    $booking = fn (): array => test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->assertOk()->json('data');
    $same = function () use ($booking): void {
        $card = homeCard($this->paxToken);
        $mine = $booking();

        expect($mine['phase'])->toBe($card['phase'])
            ->and($mine['tripSessionId'])->toBe($card['tripSessionId'])
            ->and($mine['live'])->toBe($card['live'])
            ->and($mine['pickupWalkMinutes'])->toBe($card['pickup']['walkMinutes']);
    };

    $same();

    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
    $same();

    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);
    $same();

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    $same();

    expect($booking()['tripSessionId'])->not->toBeNull()
        ->and($booking()['phase'])->toBe('on_board');
});

it('says how far is left to her drop-off while she is on board, along the stored road', function () {
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);

    expect(homeCard($this->paxToken)['live']['remainingMeters'])->toBeNull();

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $pickup = Booking::query()->whereKey($this->bookingId)->sole();
    reportPosition($this->driverToken, $this->tripId, [position((float) $pickup->pickup_lat, (float) $pickup->pickup_lng)])->assertOk();
    $far = homeCard($this->paxToken)['live']['remainingMeters'];

    reportPosition($this->driverToken, $this->tripId, [position((float) $pickup->dropoff_lat, (float) $pickup->dropoff_lng, 1)])->assertOk();
    $there = homeCard($this->paxToken)['live']['remainingMeters'];

    expect($far)->toBeInt()->toBeGreaterThan(0)
        ->and($there)->toBeInt()->toBeLessThan($far)
        ->and(test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->json('data.live.remainingMeters'))->toBe($there);
});

it('keeps the booking within its query budget with the live fields on', function () {
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    $show = fn () => test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->assertOk();
    $show();

    $queries = QueryBudget::capture($show);

    expect(count($queries))->toBeLessThanOrEqual(28, implode("\n", array_column($queries, 'sql')));
});

it('counts her on-board progress along the stored road, pickup to drop-off', function () {
    runLeavingIn($this->tripId, 10);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
    asHomeDriver($this->driverToken, 'POST', "/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    $booking = Booking::query()->whereKey($this->bookingId)->sole();

    reportPosition($this->driverToken, $this->tripId, [position((float) $booking->pickup_lat, (float) $booking->pickup_lng)])->assertOk();
    $start = homeCard($this->paxToken)['live'];

    $midLat = ((float) $booking->pickup_lat + (float) $booking->dropoff_lat) / 2;
    $midLng = ((float) $booking->pickup_lng + (float) $booking->dropoff_lng) / 2;
    reportPosition($this->driverToken, $this->tripId, [position($midLat, $midLng, 1)])->assertOk();
    $middle = homeCard($this->paxToken)['live'];

    expect($start['progressPercent'])->toBeLessThanOrEqual(5)
        ->and($middle['progressPercent'])->toBeGreaterThan($start['progressPercent'])
        ->and($middle['progressPercent'])->toBeLessThan(99)
        ->and($middle['remainingMeters'])->toBeLessThan($start['remainingMeters']);
});

it('gives her booking the stored road from her pickup to her drop-off', function () {
    $booking = Booking::query()->whereKey($this->bookingId)->sole();
    $polyline = test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->assertOk()->json('data.routePolyline');

    $points = Polyline::decode($polyline);
    $last = end($points);

    expect($points)->not->toBeEmpty()
        ->and(round($points[0]->lat, 3))->toBe(round((float) $booking->pickup_lat, 3))
        ->and(round($last->lat, 4))->toBe(round((float) $booking->dropoff_lat, 4))
        ->and(round($last->lng, 4))->toBe(round((float) $booking->dropoff_lng, 4));
});
