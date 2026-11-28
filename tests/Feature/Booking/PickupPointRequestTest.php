<?php

use App\Domains\Booking\Actions\RespondToPickupPointAction;
use App\Domains\Booking\Enums\PickupPointRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\PickupPointRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Models\Place;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Notification\Models\Notification;
use App\Domains\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Could you pick me up here instead?" — Master Plan §889's custom pickup request,
 * with the driver's three answers and the passenger's one answer back.
 */
beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');

    // `allows_custom_pickup` defaults to FALSE in the product, so a commute that
    // accepts proposals has to say so.
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id, ['allowsCustomPickup' => true]);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->first()->id;
    $this->paxToken = verifiedPassenger('01112223344');

    $this->requestId = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $this->tripId])
        ->assertStatus(201)->json('data.id');
});

function proposePickup(string $token, string $seatRequestId, array $overrides = [])
{
    return test()->withToken($token)
        ->postJson("/api/v1/seat-requests/{$seatRequestId}/pickup-request", array_merge(onTheWay(), $overrides));
}

it('records a proposal with the detour measured by us', function () {
    $pickup = proposePickup($this->paxToken, $this->requestId)->assertStatus(201)->json('data');

    expect($pickup['status'])->toBe('PENDING')
        ->and($pickup['label'])->toBe('أمام صيدلية العبور')
        // Computed from the driver's published route, and small because the point is
        // on the way.
        ->and($pickup['addedMinutes'])->toBeLessThan(2.0)
        ->and($pickup['effectiveFrom'])->toBe('next_trip');
});

/**
 * 🔴 The load-bearing test for this feature. `added_minutes` decides whether the
 * proposal is inside the driver's `max_detour_minutes`, so a passenger who could
 * supply it would be deciding how far out of their way the driver goes.
 */
it('ignores a detour the requester tries to claim', function () {
    proposePickup($this->paxToken, $this->requestId, [
        'addedMinutes' => 0.1,
        'addedKm' => 0.01,
        // And the two fields that are the driver's answer, not the request.
        'status' => 'approved',
        'alternativePlaceId' => null,
    ])->assertStatus(201);

    $pickup = PickupPointRequest::sole();

    expect($pickup->status)->toBe(PickupPointRequestStatus::Pending)
        // Our measurement, not theirs. Anything but 0.1 proves the claim was dropped
        // rather than trusted.
        ->and((float) $pickup->added_minutes)->not->toBe(0.1);
});

it('refuses a point further off the route than the driver accepts', function () {
    // Sixty kilometres north of the origin: a two-hour detour on a fifty-kilometre
    // journey, against a stated limit of ten minutes.
    proposePickup($this->paxToken, $this->requestId, ['lat' => 30.60, 'lng' => 31.40])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'PICKUP_DETOUR_TOO_LONG');

    expect(PickupPointRequest::count())->toBe(0);
});

it('refuses a proposal on a commute whose driver does not take them', function () {
    CommuteOffer::query()->whereKey($this->commuteId)->update(['allows_custom_pickup' => false]);

    proposePickup($this->paxToken, $this->requestId)
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'PICKUP_NOT_ON_COMMUTE');
});

it('refuses a second open proposal', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);

    proposePickup($this->paxToken, $this->requestId)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PICKUP_ALREADY_REQUESTED');
});

/**
 * 🔒 The proposed point is usually somebody's front door, and a proposal the driver
 * has not agreed to is not a relationship that has earned a home address.
 */
it('fuzzes the proposed point until it is approved', function () {
    $pending = proposePickup($this->paxToken, $this->requestId)->assertStatus(201)->json('data.proposedPoint');

    expect($pending['isExact'])->toBeFalse()
        ->and($pending['lat'])->toBe(round(30.0654, 3));

    $pickupId = PickupPointRequest::sole()->id;

    $approved = test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/approve")
        ->assertOk()->json('data.proposedPoint');

    // They are meeting there tomorrow morning, so the exact point is the point.
    expect($approved['isExact'])->toBeTrue()
        ->and($approved['lat'])->toBe(30.0654);
});

/**
 * An approval that only changed a status would leave everybody with a row saying
 * "yes" and a booking that still says to wait at the old gate.
 */
it('writes the agreed point onto the upcoming booking', function () {
    approveSeat($this->driverToken, $this->requestId);

    $member = GroupMember::query()->where('role', 'one_ride')->sole();

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/groups/{$member->commute_group_id}/pickup-request", onTheWay())
        ->assertStatus(201);

    $pickupId = PickupPointRequest::sole()->id;

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED');

    $booking = Booking::sole();

    expect($booking->pickup_point)->not->toBeNull()
        ->and(round($booking->pickup_point->lat, 4))->toBe(30.0654);
});

it('lets an existing member propose against their membership, not a seat request', function () {
    approveSeat($this->driverToken, $this->requestId);

    $member = GroupMember::query()->where('role', 'one_ride')->sole();

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/groups/{$member->commute_group_id}/pickup-request", onTheWay())
        ->assertStatus(201)
        ->assertJsonPath('data.groupMemberId', $member->id)
        // ERD §23.1 added `group_member_id` for exactly this: the group screen's
        // "suggest a different meeting point".
        ->assertJsonPath('data.seatRequestId', null);
});

it('lets the driver counter with a place, which moves nothing until accepted', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);
    approveSeat($this->driverToken, $this->requestId);

    $pickupId = PickupPointRequest::sole()->id;
    $place = Place::factory()->create(['lat' => 30.0660, 'lng' => 31.2400]);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/suggest-alternative", ['placeId' => $place->id])
        ->assertOk()
        ->assertJsonPath('data.status', 'SUGGESTED_ALTERNATIVE')
        ->assertJsonPath('data.alternativePlaceId', $place->id);

    /*
     * Nothing has moved: relocating somebody's morning without asking them is the mirror image of
     * what this whole flow exists to prevent.
     *
     * 🔴 Asserted as "still the point she agreed to", not as "no point at all". Feature 03 v5 §2
     * makes a pickup compulsory on every seat request and `CreateBookingAction` snapshots it, so a
     * booking now always has one — and that is what the counter-offer must leave untouched. The
     * old assertion only held because an ordinary booking's `pickup_point` was null, which was
     * itself a defect: the attendance geofence and the home screen both read that column.
     */
    expect(round((float) Booking::sole()->pickup_lat, 4))->toBe(30.0624)
        ->and($place->lat)->not->toBe(Booking::sole()->pickup_lat);

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/pickup-requests/{$pickupId}/accept-alternative")
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED');

    // And now it is the PLACE's point, not the one originally proposed — that was
    // the whole content of the counter-offer.
    $booking = Booking::sole()->refresh();

    expect($booking->pickup_place_id)->toBe($place->id)
        ->and(round($booking->pickup_point->lat, 4))->toBe(30.066);
});

it('lets the driver refuse, and closes the conversation', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);

    $pickupId = PickupPointRequest::sole()->id;

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/reject")
        ->assertOk()
        ->assertJsonPath('data.status', 'REJECTED');

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/approve")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PICKUP_REQUEST_NOT_PENDING');
});

/**
 * 🔒 A pickup request names a place a real person stands at every morning.
 */
it('hides a proposal from every driver but the one it was addressed to', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);

    $pickupId = PickupPointRequest::sole()->id;

    fakeOtpSender();
    $otherDriver = approvedDriver(phone: '01223339999', devicePublicId: 'driver-2', seed: 2);

    // 404, not 403: a 403 would confirm the id exists.
    test()->withToken($otherDriver)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/approve")
        ->assertStatus(404);

    test()->withToken($otherDriver)->getJson('/api/v1/driver/pickup-requests')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // The driver it was addressed to does see it, through the seat-request key.
    test()->withToken($this->driverToken)->getJson('/api/v1/driver/pickup-requests')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('refuses a proposal against somebody else seat request', function () {
    $stranger = verifiedPassenger('01223334455', device: 'pax-3');

    proposePickup($stranger, $this->requestId)->assertStatus(404);

    expect(PickupPointRequest::count())->toBe(0);
});

it('refuses a proposal once the seat request has been answered', function () {
    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/seat-requests/{$this->requestId}/reject", ['reasonCode' => 'car_full'])->assertOk();

    proposePickup($this->paxToken, $this->requestId)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'SEAT_REQUEST_NOT_PENDING');
});

it('tells the driver whose request it is, on which commute, and from where to where', function () {
    approveSeat($this->driverToken, $this->requestId);

    $member = GroupMember::query()->where('role', 'one_ride')->sole();

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/groups/{$member->commute_group_id}/pickup-request", onTheWay())
        ->assertStatus(201);

    $row = test()->withToken($this->driverToken)
        ->getJson("/api/v1/driver/pickup-requests?commuteId={$this->commuteId}&status=PENDING")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->json('data.0');

    $booking = Booking::sole();

    expect($row['commuteId'])->toBe($this->commuteId)
        ->and($row['commuteGroupId'])->toBe($member->commute_group_id)
        ->and($row['tripId'])->toBe($booking->scheduled_trip_id)
        ->and($row['bookingId'])->toBe($booking->id)
        ->and($row['passenger']['publicFirstName'])->not->toBeEmpty()
        ->and($row['passenger'])->toHaveKeys(['id', 'avatarPath'])
        ->and($row['currentPoint']['isExact'])->toBeTrue()
        ->and(round($row['currentPoint']['lat'], 4))->toBe(round((float) $booking->pickup_lat, 4))
        ->and($row['proposedPoint'])->toHaveKey('label')
        ->and($row['proposedPoint']['isExact'])->toBeFalse();

    test()->withToken($this->driverToken)
        ->getJson('/api/v1/driver/pickup-requests?status=APPROVED')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    test()->withToken($this->driverToken)
        ->getJson('/api/v1/driver/pickup-requests?commuteId=01JUNKJUNKJUNKJUNKJUNKJUNK')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('names the driver counter-offer on the passenger list and pushes each step', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);

    expect(Notification::query()->where('type', 'pickup_change_requested')->first()?->data)
        ->toMatchArray(['pickupRequestId' => PickupPointRequest::sole()->id, 'commuteId' => $this->commuteId]);

    $pickupId = PickupPointRequest::sole()->id;
    $place = Place::factory()->create(['lat' => 30.0660, 'lng' => 31.2400]);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/suggest-alternative", ['placeId' => $place->id])
        ->assertOk();

    $mine = test()->withToken($this->paxToken)
        ->getJson("/api/v1/pickup-requests?seatRequestId={$this->requestId}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->json('data.0');

    expect($mine['seatRequestId'])->toBe($this->requestId)
        ->and($mine['commuteId'])->toBe($this->commuteId)
        ->and($mine['alternativePlace']['id'])->toBe($place->id)
        ->and($mine['alternativePlace']['lat'])->toBe(30.066)
        ->and($mine['alternativePlace']['isExact'])->toBeTrue()
        ->and($mine)->not->toHaveKey('passenger');

    expect(Notification::query()->where('type', 'pickup_change_alternative')->first()?->data)
        ->toMatchArray(['pickupRequestId' => $pickupId, 'seatRequestId' => $this->requestId]);

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/pickup-requests/{$pickupId}/accept-alternative")
        ->assertOk();

    expect(Notification::query()->where('type', 'pickup_change_alternative_accepted')->exists())->toBeTrue();
});

it('pushes the driver answer to the passenger', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);

    $pickupId = PickupPointRequest::sole()->id;

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/reject")
        ->assertOk();

    expect(Notification::query()->where('type', 'pickup_change_rejected')->first()?->data)
        ->toMatchArray(['pickupRequestId' => $pickupId]);
});

it('lets the passenger keep her pickup instead of the driver spot, and tells the driver', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);
    approveSeat($this->driverToken, $this->requestId);

    $pickupId = PickupPointRequest::sole()->id;
    $place = Place::factory()->create(['lat' => 30.0660, 'lng' => 31.2400]);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/pickup-requests/{$pickupId}/suggest-alternative", ['placeId' => $place->id])
        ->assertOk();

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/pickup-requests/{$pickupId}/keep-current")
        ->assertOk()
        ->assertJsonPath('data.status', 'ALTERNATIVE_DECLINED');

    expect(round((float) Booking::sole()->refresh()->pickup_lat, 4))->toBe(30.0624)
        ->and(Notification::query()->where('type', 'pickup_change_alternative_declined')->first()?->data)
        ->toMatchArray(['pickupRequestId' => $pickupId, 'commuteId' => $this->commuteId]);

    test()->withToken($this->driverToken)
        ->getJson('/api/v1/driver/pickup-requests?status=PENDING,SUGGESTED_ALTERNATIVE')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/pickup-requests/{$pickupId}/keep-current")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PICKUP_REQUEST_NOT_PENDING');
});

it('refuses keep-current on a request the driver has not countered', function () {
    proposePickup($this->paxToken, $this->requestId)->assertStatus(201);

    test()->withToken($this->paxToken)
        ->postJson('/api/v1/pickup-requests/'.PickupPointRequest::sole()->id.'/keep-current')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PICKUP_REQUEST_NOT_PENDING');
});

it('shows the approved point and her label as the meeting point on her booking', function () {
    approveSeat($this->driverToken, $this->requestId);

    $member = GroupMember::query()->where('role', 'one_ride')->sole();

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/groups/{$member->commute_group_id}/pickup-request", onTheWay())
        ->assertStatus(201);

    test()->withToken($this->driverToken)
        ->postJson('/api/v1/driver/pickup-requests/'.PickupPointRequest::sole()->id.'/approve')
        ->assertOk();

    $booking = Booking::sole();

    $meetingPoint = test()->withToken($this->paxToken)
        ->getJson("/api/v1/bookings/{$booking->id}")
        ->assertOk()
        ->json('data.meetingPoint');

    expect($meetingPoint)->not->toBeNull()
        ->and($meetingPoint['label'])->toBe(onTheWay()['label'])
        ->and($meetingPoint['isExact'])->toBeTrue()
        ->and(round($meetingPoint['lat'], 4))->toBe(30.0654);
});

it('expires an unanswered pickup change when the morning it was for departs, and keeps her old point', function () {
    approveSeat($this->driverToken, $this->requestId);
    $member = GroupMember::query()->where('role', 'one_ride')->sole();

    $pickup = test()->flushHeaders()->withToken($this->paxToken)
        ->postJson("/api/v1/groups/{$member->commute_group_id}/pickup-request", onTheWay())
        ->assertStatus(201)->json('data');

    $departure = ScheduledTrip::query()->findOrFail($this->tripId)->departure_at;
    expect($pickup['expiresAt'])->toBe($departure->toIso8601String());

    $before = Booking::query()->where('scheduled_trip_id', $this->tripId)->sole()->pickup_point;

    test()->travelTo($departure->copy()->addMinute());
    $this->artisan('requests:expire')->assertSuccessful();

    $row = PickupPointRequest::query()->findOrFail($pickup['id']);
    expect($row->status)->toBe(PickupPointRequestStatus::Expired)
        ->and($row->expired_at)->not->toBeNull()
        ->and(Booking::query()->where('scheduled_trip_id', $this->tripId)->sole()->pickup_point)->toEqual($before)
        ->and(Notification::query()->where('type', 'pickup_change_expired')->where('channel', 'in_app')->count())->toBe(1)
        ->and(Notification::query()->where('type', 'pickup_change_expired_for_driver')->where('channel', 'in_app')->count())->toBe(1);

    expect(fn () => app(RespondToPickupPointAction::class)->approve($row))
        ->toThrow(DomainException::class);
});

it('expires a pickup change on demand for tests, once', function () {
    config(['rafeeq.testing.api' => true]);

    $pickup = proposePickup($this->paxToken, $this->requestId)->assertStatus(201)->json('data');

    test()->flushHeaders()->withToken(verifiedPassenger('01155667788', device: 'pax-9'))
        ->postJson("/api/v1/testing/pickup-requests/{$pickup['id']}/expire")->assertNotFound();

    test()->flushHeaders()->withToken($this->driverToken)
        ->postJson("/api/v1/testing/pickup-requests/{$pickup['id']}/expire")
        ->assertOk()
        ->assertJsonPath('data.status', 'EXPIRED');

    test()->flushHeaders()->withToken($this->paxToken)
        ->postJson("/api/v1/testing/pickup-requests/{$pickup['id']}/expire")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PICKUP_REQUEST_NOT_PENDING');
});

it('expires several open pickup changes in one sweep', function () {
    approveSeat($this->driverToken, $this->requestId);
    $member = GroupMember::query()->where('role', 'one_ride')->sole();

    test()->flushHeaders()->withToken($this->paxToken)
        ->postJson("/api/v1/groups/{$member->commute_group_id}/pickup-request", onTheWay())->assertStatus(201);

    $other = PickupPointRequest::query()->sole()->replicate();
    $other->forceFill(['id' => (string) Str::ulid(), 'expires_at' => null])->save();
    PickupPointRequest::query()->update(['expires_at' => null]);

    $this->artisan('requests:expire')->assertSuccessful();
    expect(PickupPointRequest::query()->whereNotNull('expires_at')->count())->toBe(2);

    test()->travelTo(ScheduledTrip::query()->findOrFail($this->tripId)->departure_at->copy()->addMinute());
    $this->artisan('requests:expire')->assertSuccessful();

    expect(PickupPointRequest::query()->where('status', PickupPointRequestStatus::Expired->value)->count())->toBe(2);
});
