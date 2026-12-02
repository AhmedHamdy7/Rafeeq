<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->goingId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->patchJson("/api/v1/commutes/{$this->goingId}", [
        'return' => ['enabled' => true, 'leaveAtLocal' => '17:10'],
    ])->assertOk();
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->goingId}/publish")->assertOk();

    $this->returnId = (string) CommuteOffer::query()->where('return_of_commute_id', $this->goingId)->value('id');
    $this->tripId = (string) ScheduledTrip::query()->where('commute_offer_id', $this->goingId)->orderBy('trip_date')->value('id');
    $this->paxToken = verifiedPassenger('01112223344');
});

function askBoth(string $token, string $commuteId, string $tripId, array $overrides = [])
{
    return requestSeat($token, $commuteId, ['scheduledTripId' => $tripId, 'withReturn' => true, ...$overrides]);
}

function pushesOf(NotificationType $type)
{
    return OutboxEvent::query()->get()->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === $type->value);
}

it('creates both legs in one call with one requestGroupId and one push', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->assertStatus(201)->json('data');

    $legs = SeatRequest::query()->orderBy('id')->get();
    $return = $legs->firstWhere('commute_offer_id', $this->returnId);

    expect($legs)->toHaveCount(2)
        ->and($legs->pluck('request_group_id')->unique()->all())->toBe([$data['requestGroupId']])
        ->and($data['returnLeg']['seatRequestId'])->toBe($return->id)
        ->and((float) $return->requested_pickup_lat)->toBe(30.0684)
        ->and((float) $return->requested_dropoff_lat)->toBe(30.0624)
        ->and(pushesOf(NotificationType::SeatRequested))->toHaveCount(1)
        ->and(pushesOf(NotificationType::SeatRequested)->first()->payload['data']['requestGroupId'])->toBe($data['requestGroupId']);
});

it('refuses withReturn on a trip with no linked way back', function () {
    $other = readyCommute($this->driverToken, Vehicle::sole()->id, schedule: ['promisedArrivalTime' => '13:00:00']);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$other}/publish")->assertOk();
    $trip = ScheduledTrip::query()->where('commute_offer_id', $other)->orderBy('trip_date')->value('id');

    askBoth($this->paxToken, $other, $trip)->assertStatus(422)->assertJsonPath('error.code', 'RETURN_NOT_LINKED');
});

it('approves both legs together and never one alone', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$data['id']}/approve")
        ->assertStatus(409)->assertJsonPath('error.code', 'SEAT_REQUEST_GROUPED');

    $approval = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-request-groups/{$data['requestGroupId']}/approve")
        ->assertStatus(201)->json();

    expect(SeatRequest::query()->pluck('status')->unique()->all())->toBe([SeatRequestStatus::Approved])
        ->and(Booking::query()->count())->toBe(2)
        ->and($approval['data']['otherLegs'][0]['waitlisted'])->toBeFalse()
        ->and($approval['data']['firstRide']['seatsTaken'])->toBe(1)
        ->and($approval['meta']['undo']['token'])->toBeString()
        ->and(pushesOf(NotificationType::SeatApproved))->toHaveCount(1);
});

it('waitlists only the way back when its day is full', function () {
    ScheduledTrip::query()->where('commute_offer_id', $this->returnId)->update(['seats_taken' => 3]);

    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    $approval = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-request-groups/{$data['requestGroupId']}/approve")
        ->assertStatus(201)->json('data');

    expect($approval['otherLegs'][0]['waitlisted'])->toBeTrue()
        ->and(SeatRequest::query()->where('commute_offer_id', $this->returnId)->sole()->status)->toBe(SeatRequestStatus::Waitlisted)
        ->and(SeatRequest::query()->where('commute_offer_id', $this->goingId)->sole()->status)->toBe(SeatRequestStatus::Approved);
});

it('declines both legs with a reason she sees, alternatives, and nothing on his record', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-request-groups/{$data['requestGroupId']}/reject", [
        'reasonCode' => 'car_full', 'note' => 'Full that week',
    ])->assertOk()->assertJsonPath('meta.undo.token', fn ($token) => is_string($token));

    expect(SeatRequest::query()->pluck('status')->unique()->all())->toBe([SeatRequestStatus::Rejected])
        ->and(ReliabilityEvent::query()->count())->toBe(0);

    test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/seat-requests/{$data['id']}")
        ->assertJsonPath('data.declineReason', ['code' => 'car_full', 'note' => 'Full that week'])
        ->assertJsonStructure(['data' => ['alternatives' => ['count', 'aroundLocal', 'date']]]);
});

it('needs a reason to decline', function () {
    $id = requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/reject")
        ->assertStatus(422);
});

it('withdraws both legs when she cancels one', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    test()->flushHeaders()->withToken($this->paxToken)->deleteJson("/api/v1/seat-requests/{$data['returnLeg']['seatRequestId']}")->assertOk();

    expect(SeatRequest::query()->pluck('status')->unique()->all())->toBe([SeatRequestStatus::Withdrawn]);
});

it('expires both legs together', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    SeatRequest::query()->whereKey($data['id'])->update(['expires_at' => now()->subMinute()]);
    test()->artisan('requests:expire')->assertSuccessful();

    expect(SeatRequest::query()->pluck('status')->unique()->all())->toBe([SeatRequestStatus::Expired])
        ->and(pushesOf(NotificationType::SeatRequestExpired))->toHaveCount(1);
});

it('suggests a pickup on the going leg and moves the whole group to her answer', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId, ['origin' => ['lat' => 30.0600, 'lng' => 31.3600, 'label' => 'Home area']])->json('data');

    $countered = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$data['returnLeg']['seatRequestId']}/counteroffer", [
        'pickup' => ['lat' => 30.0630, 'lng' => 31.3300, 'label' => 'Petrol station'],
        'note' => 'Gate 2 is on my road.',
    ])->assertOk()->json();

    expect($countered['data']['id'])->toBe($data['id'])
        ->and(SeatRequest::query()->pluck('status')->unique()->all())->toBe([SeatRequestStatus::Counteroffered])
        ->and($countered['meta']['undo']['token'])->toBeString();

    $mine = test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/seat-requests/{$data['id']}")->json('data.counteroffer');

    expect($mine['note'])->toBe('Gate 2 is on my road.')
        ->and($mine['allowKeep'])->toBeFalse()
        ->and($mine['askedPoint']['label'])->toBe('Ring Road, Rehab exit')
        ->and($mine['suggestedPoint']['label'])->toBe('Petrol station')
        ->and($mine['suggestedPoint']['walkMinutes'])->toBeInt()
        ->and($mine)->toHaveKeys(['sameArrival', 'answerBy']);

    test()->flushHeaders()->withToken($this->paxToken)->postJson("/api/v1/seat-requests/{$data['id']}/counteroffer/keep")
        ->assertStatus(409)->assertJsonPath('error.code', 'KEEP_NOT_ALLOWED');
});

it('books her own pickup at once when the driver allowed it, and tells him she kept it', function () {
    $id = requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/counteroffer", [
        'pickup' => ['lat' => 30.0630, 'lng' => 31.3300, 'label' => 'Petrol station'],
        'allowKeep' => true,
    ])->assertOk();

    test()->flushHeaders()->withToken($this->paxToken)->postJson("/api/v1/seat-requests/{$id}/counteroffer/keep")
        ->assertStatus(201)
        ->assertJsonPath('data.seatRequest.status', 'APPROVED')
        ->assertJsonPath('data.firstRide.stopLabel', 'Ring Road, Rehab exit');

    expect((float) SeatRequest::query()->findOrFail($id)->requested_pickup_lat)->toBe(30.0624)
        ->and(pushesOf(NotificationType::SeatCounterofferAnswered)->first()->payload['data']['choice'])->toBe('kept');
});

it('undoes a suggested pickup before she is told', function () {
    $id = requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id');

    $undo = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/counteroffer", [
        'pickup' => ['lat' => 30.0630, 'lng' => 31.3300, 'label' => 'Petrol station'],
    ])->json('meta.undo');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertOk();

    expect(SeatRequest::query()->findOrFail($id)->status)->toBe(SeatRequestStatus::Pending)
        ->and(SeatRequest::query()->findOrFail($id)->counteroffer_pickup_lat)->toBeNull()
        ->and(pushesOf(NotificationType::PickupSuggested))->toHaveCount(0);
});

it('undoes an accept: no booking, the seat back, the request pending', function () {
    $id = requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id');

    $undo = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/approve")
        ->assertStatus(201)->json('meta.undo');

    expect(Booking::query()->count())->toBe(1);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertOk();

    expect(Booking::query()->count())->toBe(0)
        ->and(ScheduledTrip::query()->findOrFail($this->tripId)->seats_taken)->toBe(0)
        ->and(SeatRequest::query()->findOrFail($id)->status)->toBe(SeatRequestStatus::Pending)
        ->and(pushesOf(NotificationType::SeatApproved))->toHaveCount(0)
        ->and(Notification::query()->where('type', NotificationType::SeatApproved->value)->count())->toBe(0);
});

it('books the free days of a weekly request and waitlists the full ones', function () {
    $id = requestSeat($this->paxToken, $this->goingId, [
        'commitment' => 'every_week',
        'scheduledTripId' => null,
        'requestedDaysMask' => DaysMask::weekdaysSunToThu()->value,
    ])->json('data.id');

    $full = ScheduledTrip::query()->where('commute_offer_id', $this->goingId)->orderBy('trip_date')->skip(1)->first();
    $full->forceFill(['seats_taken' => $full->seats_total])->save();

    $approval = test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/approve")
        ->assertStatus(201)->json('data');

    $skipped = collect($approval['skippedDays'])->firstWhere('date', $full->trip_date->toDateString());

    expect($skipped['reason'])->toBe('full')
        ->and($skipped['waitlisted'])->toBeTrue()
        ->and($approval['firstRide'])->toHaveKeys(['date', 'pickupLocal', 'stopLabel', 'seatsTaken', 'seatsTotal', 'keepPiastres']);
});

function returnOptionsOf(string $token, string $id): ?array
{
    return test()->flushHeaders()->withToken($token)->getJson("/api/v1/seat-requests/{$id}")->assertOk()->json('data.returnOptions');
}

it('offers the same driver\'s way back (P-11)', function () {
    $id = requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id');
    $options = returnOptionsOf($this->paxToken, $id);

    expect($options['sameDriver']['commuteId'])->toBe($this->returnId)
        ->and($options['sameDriver']['leaveAtLocal'])->toBe('17:10')
        ->and($options['date'])->toBe(ScheduledTrip::query()->findOrFail($this->tripId)->trip_date->toDateString())
        ->and($options['covered'])->toBeNull();
});

it('counts other drivers\' rides back when this driver has none (P-11)', function () {
    CommuteOffer::query()->whereKey($this->returnId)->update(['status' => 'archived']);
    $id = requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id');

    $options = returnOptionsOf($this->paxToken, $id);

    expect($options['sameDriver'])->toBeNull()
        ->and($options['count'])->toBe(0)
        ->and($options)->toHaveKeys(['firstLeaveLocal', 'minPricePiastres']);
});

it('says the way back is covered by her own request (P-11)', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    expect(returnOptionsOf($this->paxToken, $data['id'])['covered'])->toBe([
        'by' => 'seat_request', 'id' => $data['returnLeg']['seatRequestId'], 'driverFirstName' => CommuteOffer::query()->findOrFail($this->returnId)->driverProfile->user->public_first_name,
    ]);
});

it('says the way back is covered by her watch, and by her booking ahead of it (P-11)', function () {
    $passenger = User::query()->whereKey(SeatRequest::query()->findOrFail(requestSeat($this->paxToken, $this->goingId, ['scheduledTripId' => $this->tripId])->json('data.id'))->passenger_user_id)->firstOrFail();
    $id = SeatRequest::query()->where('passenger_user_id', $passenger->id)->latest('created_at')->value('id');
    $watch = CommuteDemand::factory()->create(['passenger_user_id' => $passenger->id, 'status' => CommuteDemandStatus::Active, 'direction' => CommuteDirection::Return]);

    expect(returnOptionsOf($this->paxToken, $id)['covered'])->toBe(['by' => 'watch', 'id' => (string) $watch->id, 'driverFirstName' => null]);

    $backTrip = ScheduledTrip::query()->where('commute_offer_id', $this->returnId)->where('trip_date', ScheduledTrip::query()->findOrFail($this->tripId)->trip_date)->firstOrFail();
    $booking = Booking::factory()->create(['passenger_user_id' => $passenger->id, 'scheduled_trip_id' => $backTrip->id, 'driver_profile_id' => CommuteOffer::query()->findOrFail($this->returnId)->driver_profile_id, 'status' => BookingStatus::Confirmed]);

    expect(returnOptionsOf($this->paxToken, $id)['covered'])->toBe([
        'by' => 'booking', 'id' => (string) $booking->id, 'driverFirstName' => CommuteOffer::query()->findOrFail($this->returnId)->driverProfile->user->public_first_name,
    ]);
});

it('has no ride-back options on a way-back request (P-11)', function () {
    $data = askBoth($this->paxToken, $this->goingId, $this->tripId)->json('data');

    expect(returnOptionsOf($this->paxToken, $data['returnLeg']['seatRequestId']))->toBeNull();
});
