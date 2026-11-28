<?php

use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\AutoBook;
use App\Domains\Booking\Support\SuggestedStop;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->tripId = (string) ScheduledTrip::query()->orderBy('trip_date')->value('id');
    $this->paxToken = verifiedPassenger('01112223344');
});

function atHisStops(array $overrides = []): array
{
    return [
        'pickup' => ['lat' => 30.0594, 'lng' => 31.4913, 'label' => 'Rehab Gate 2'],
        'dropoff' => ['lat' => 30.0714, 'lng' => 30.9716, 'label' => 'Smart Village B6'],
        ...$overrides,
    ];
}

function fitPushes(NotificationType $type)
{
    return OutboxEvent::query()->get()->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === $type->value);
}

function enableAutoBook(string $token, string $commuteId): void
{
    test()->flushHeaders()->withToken($token)->patchJson("/api/v1/commutes/{$commuteId}/auto-book", ['enabled' => true])
        ->assertOk()->assertJsonPath('data.autoBook.enabled', true);
}

it('tells the driver in the push whether the request fits (D-12)', function () {
    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])->assertStatus(201);
    requestSeat(verifiedPassenger('01112223355', device: 'pax-2'), $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201);

    expect(fitPushes(NotificationType::SeatRequested)->map(fn ($event) => $event->payload['data']['fits'])->values()->all())->toBe(['1', '0']);
});

it('draws the request card with fit, rider, days, deadline and suggested stop (D-13)', function () {
    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])->assertStatus(201);
    requestSeat(verifiedPassenger('01112223355', device: 'pax-2'), $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201);

    $rows = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?status=PENDING&sort=best')
        ->assertOk()->json('data');

    expect($rows[0]['fit']['level'])->toBe('fits')
        ->and($rows[0]['fit']['pickupIsYourStop'])->toBeTrue()
        ->and($rows[0]['fit']['addedMinutes'])->toBe(0)
        ->and($rows[0]['fit']['leg'])->toBe('going')
        ->and($rows[0]['suggestedStop'])->toBeNull()
        ->and($rows[1]['fit']['level'])->toBe('costs')
        ->and($rows[1]['fit'])->toHaveKeys(['addedMinutes', 'arrivesOnTime', 'projectedArrivalLocal', 'lateMinutes', 'stopLabel', 'dropoffLabel', 'stillLeaveAtLocal'])
        ->and($rows[1]['rider'])->toHaveKeys(['firstName', 'rating', 'rides', 'onTimeRate', 'photoUrl'])
        ->and($rows[1]['days'][0])->toBe(['date' => ScheduledTrip::query()->findOrFail($this->tripId)->trip_date->toDateString(), 'state' => 'seat'])
        ->and($rows[1])->toHaveKeys(['answerBy', 'answerByLocal', 'requestGroupId', 'returnLeg', 'suggestedStop']);
});

it('marks a day with one seat left as last_seat and a full one as full', function () {
    ScheduledTrip::query()->whereKey($this->tripId)->update(['seats_taken' => 2]);
    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201);

    expect(test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests')->json('data.0.days.0.state'))->toBe('last_seat');
});

it('sorts best fit first, then the earliest answer deadline', function () {
    $later = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])->json('data.id');
    $fits = requestSeat(verifiedPassenger('01112223355', device: 'pax-2'), $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])->json('data.id');
    $earlier = requestSeat(verifiedPassenger('01112223366', device: 'pax-3'), $this->commuteId, ['scheduledTripId' => $this->tripId])->json('data.id');
    SeatRequest::query()->whereKey($earlier)->update(['expires_at' => now()->addHour()]);

    $ids = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?sort=best')->json('data.*.id');

    expect($ids)->toBe([$fits, $earlier, $later]);
});

it('counts the three tabs and lists EXPIRED answers within the window (D-19)', function () {
    $answered = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])->json('data.id');
    requestSeat(verifiedPassenger('01112223355', device: 'pax-2'), $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201);
    $old = requestSeat(verifiedPassenger('01112223366', device: 'pax-3'), $this->commuteId, ['scheduledTripId' => $this->tripId])->json('data.id');

    SeatRequest::query()->whereKey($answered)->update(['status' => SeatRequestStatus::Expired->value, 'updated_at' => now()->subDays(3)]);
    SeatRequest::query()->whereKey($old)->update(['status' => SeatRequestStatus::Expired->value, 'updated_at' => now()->subDays(40)]);

    $page = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?status=APPROVED,REJECTED,EXPIRED,COUNTEROFFERED')->assertOk();

    expect($page->json('data.*.id'))->toBe([$answered])
        ->and($page->json('meta.counts'))->toBe(['needsYou' => 1, 'waitingList' => 0, 'answered' => 1]);
});

it('books a fitting request at once when auto-book is on, and tells the driver (P-12, D-17)', function () {
    enableAutoBook($this->driverToken, $this->commuteId);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])
        ->assertStatus(201)
        ->assertJsonPath('data.seatRequest.status', 'APPROVED')
        ->assertJsonPath('data.bookedInstantly', true)
        ->assertJsonCount(1, 'data.bookings');

    expect(fitPushes(NotificationType::RiderAutoBooked))->toHaveCount(1)
        ->and(fitPushes(NotificationType::SeatRequested))->toHaveCount(0);
});

it('leaves a request that does not fit for the driver', function () {
    enableAutoBook($this->driverToken, $this->commuteId);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])
        ->assertStatus(201)->assertJsonPath('data.status', 'PENDING');
});

it('waitlists a fitting request on a full day', function () {
    enableAutoBook($this->driverToken, $this->commuteId);
    ScheduledTrip::query()->whereKey($this->tripId)->update(['seats_taken' => 3]);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])
        ->assertStatus(201)->assertJsonPath('data.status', 'WAITLISTED');
});

it('gives the last seat to one instant booking only', function () {
    enableAutoBook($this->driverToken, $this->commuteId);
    ScheduledTrip::query()->whereKey($this->tripId)->update(['seats_taken' => 2]);

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])->assertStatus(201)->assertJsonPath('data.bookedInstantly', true);
    requestSeat(verifiedPassenger('01112223355', device: 'pax-2'), $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])->assertStatus(201)->assertJsonPath('data.status', 'WAITLISTED');

    expect(Booking::query()->where('scheduled_trip_id', $this->tripId)->count())->toBe(1)
        ->and(ScheduledTrip::query()->findOrFail($this->tripId)->seats_taken)->toBe(3);
});

it('lets a verified rider with no rating yet book at once, and holds back a low rating (Q-3)', function () {
    expect(AutoBook::passes(FitLevel::Fits, true, null, 45))->toBeTrue()
        ->and(AutoBook::passes(FitLevel::Fits, true, 4.5, 45))->toBeTrue()
        ->and(AutoBook::passes(FitLevel::Fits, true, 4.4, 45))->toBeFalse()
        ->and(AutoBook::passes(FitLevel::Fits, false, 5.0, 45))->toBeFalse()
        ->and(AutoBook::passes(FitLevel::Costs, true, 5.0, 45))->toBeFalse();
});

it('suggests auto-book once after two fitting accepts (D-17)', function () {
    foreach (['01112223355', '01112223366'] as $i => $phone) {
        $id = requestSeat(verifiedPassenger($phone, device: "pax-{$i}"), $this->commuteId, ['scheduledTripId' => $this->tripId, ...atHisStops()])->json('data.id');
        approveSeat($this->driverToken, $id);
    }

    $suggestion = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests')->json('meta.autoBookSuggestion');

    expect($suggestion['commuteId'])->toBe($this->commuteId)
        ->and($suggestion['examples'])->toHaveCount(2);

    test()->flushHeaders()->withToken($this->driverToken)->patchJson("/api/v1/commutes/{$this->commuteId}/auto-book", ['enabled' => false])->assertOk();

    expect(test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests')->json('meta.autoBookSuggestion'))->toBeNull()
        ->and(CommuteOffer::query()->findOrFail($this->commuteId)->auto_book_offered_at)->not->toBeNull();
});

function stopCandidate(array $overrides = []): array
{
    return ['stopId' => 's', 'label' => 'Gate', 'walkMinutes' => 4, 'addedMinutes' => 0, 'isHisStop' => true, 'isHerPickup' => false, 'beforeHerDropoff' => true, ...$overrides];
}

it('suggests only his own stops (rules 1 and 6)', function () {
    expect(SuggestedStop::choose([stopCandidate(['isHisStop' => false])], 10))->toBeNull()
        ->and(SuggestedStop::choose([stopCandidate()], 10)['stopId'])->toBe('s');
});

it('uses her walk to each stop (rule 2) and drops walks over the limit (rule 3)', function () {
    expect(SuggestedStop::choose([stopCandidate(['walkMinutes' => 11])], 10))->toBeNull()
        ->and(SuggestedStop::choose([stopCandidate(['walkMinutes' => 10])], 10)['walkMinutes'])->toBe(10);
});

it('drops a stop that would make her miss her own trip (rule 3)', function () {
    expect(SuggestedStop::choose([stopCandidate(['beforeHerDropoff' => false])], 10))->toBeNull();
});

it('sorts by minutes added for him, then by her walk (rule 4)', function () {
    $chosen = SuggestedStop::choose([
        stopCandidate(['stopId' => 'far', 'walkMinutes' => 8]),
        stopCandidate(['stopId' => 'near', 'walkMinutes' => 3]),
        stopCandidate(['stopId' => 'costly', 'walkMinutes' => 1, 'addedMinutes' => 2]),
    ], 10);

    expect($chosen['stopId'])->toBe('near');
});

it('is null when no stop is left (rule 5)', function () {
    expect(SuggestedStop::choose([], 10))->toBeNull()
        ->and(SuggestedStop::choose([stopCandidate(['isHerPickup' => true])], 10))->toBeNull();
});
