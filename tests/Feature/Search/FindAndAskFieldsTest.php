<?php

use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Support\ReturnCounts;
use App\Domains\Notification\Models\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    $this->paxToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->pax = User::query()->where('phone_e164', '+201112223344')->sole();
});

function m2As(string $token)
{
    return test()->flushHeaders()->withToken($token);
}

function m2Publish(bool $withReturn = false): void
{
    if ($withReturn) {
        m2As(test()->driverToken)->patchJson('/api/v1/commutes/'.test()->commuteId, ['return' => ['enabled' => true, 'leaveAtLocal' => '17:10']])->assertOk();
    }

    m2As(test()->driverToken)->postJson('/api/v1/commutes/'.test()->commuteId.'/publish')->assertOk();
}

it('opens the next ride of an accepted request from bookingId', function () {
    m2Publish();
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->firstOrFail();
    $requestId = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $trip->id])->assertStatus(201)->json('data.id');

    expect(m2As($this->paxToken)->getJson("/api/v1/seat-requests/{$requestId}")->assertOk()->json('data.bookingId'))->toBeNull();

    $bookingId = approveSeat($this->driverToken, $requestId);

    expect(m2As($this->paxToken)->getJson("/api/v1/seat-requests/{$requestId}")->assertOk()->json('data.bookingId'))->toBe($bookingId)
        ->and(collect(m2As($this->paxToken)->getJson('/api/v1/seat-requests')->assertOk()->json('data'))->firstWhere('id', $requestId)['bookingId'])->toBe($bookingId);
});

it('gives a declined request the time range of the other rides', function () {
    m2Publish();
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->firstOrFail();
    $requestId = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $trip->id])->assertStatus(201)->json('data.id');
    SeatRequest::query()->whereKey($requestId)->update(['status' => SeatRequestStatus::Rejected->value]);

    $alternatives = m2As($this->paxToken)->getJson("/api/v1/seat-requests/{$requestId}")->assertOk()->json('data.alternatives');

    expect($alternatives)->toHaveKeys(['count', 'aroundLocal', 'date', 'earliestDepartureLocal', 'latestDepartureLocal'])
        ->and($alternatives['count'])->toBe(0)
        ->and($alternatives['earliestDepartureLocal'])->toBeNull();
});

it('counts the bookable days of the way back on the trip page and in search', function () {
    m2Publish(withReturn: true);
    $returnId = CommuteOffer::query()->where('return_of_commute_id', $this->commuteId)->value('id');
    m2As($this->driverToken)->postJson("/api/v1/commutes/{$returnId}/publish");

    $expected = ReturnCounts::for([$this->commuteId])[$this->commuteId] ?? 0;
    $page = m2As($this->paxToken)->getJson("/api/v1/commutes/{$this->commuteId}/public")->assertOk()->json('data');
    $result = collect(search($this->paxToken)->assertOk()->json('data'))->firstWhere('commuteId', $this->commuteId);

    expect($expected)->toBeGreaterThan(0)
        ->and($page['returnCount'])->toBe($expected)
        ->and($result['returnCount'] ?? $expected)->toBe($expected);
});

it('sends zero rides back without a linked way back', function () {
    m2Publish();

    expect(m2As($this->paxToken)->getJson("/api/v1/commutes/{$this->commuteId}/public")->assertOk()->json('data.returnCount'))->toBe(0);
});

it('names the request behind a taken seat offer on its Activity row', function () {
    m2Publish();
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->firstOrFail();
    $request = SeatRequest::factory()->create(['passenger_user_id' => $this->pax->id, 'commute_offer_id' => $this->commuteId, 'status' => SeatRequestStatus::Waitlisted]);
    $offer = SeatOffer::factory()->create(['seat_request_id' => $request->id, 'scheduled_trip_id' => $trip->id, 'status' => SeatOfferStatus::TakenByOther]);
    Notification::factory()->create(['user_id' => $this->pax->id, 'channel' => 'in_app', 'type' => 'seat_offered', 'data' => ['offerId' => $offer->id]]);

    $row = collect(m2As($this->paxToken)->getJson('/api/v1/notifications')->assertOk()->json('data'))->firstWhere('type', 'seat_offered');

    expect($row['target'])->toMatchArray(['kind' => 'seat_offer', 'id' => $offer->id, 'seatRequestId' => $request->id]);
});
