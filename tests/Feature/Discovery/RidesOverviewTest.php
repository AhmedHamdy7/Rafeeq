<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Trip\Enums\WarningFeeStatus;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\MemberWarning;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->token = verifiedPassenger('01112223344');
    $this->pax = User::query()->where('phone_e164', '+201112223344')->sole();
    $this->driverId = CommuteOffer::query()->findOrFail($this->commuteId)->driver_profile_id;
});

function overview(string $token): array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/rides/overview')->assertOk()->json('data');
}

it('builds the Rides tab in one call (P-33)', function () {
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->firstOrFail();
    $weekly = SeatRequest::factory()->create(['passenger_user_id' => $this->pax->id, 'commute_offer_id' => $this->commuteId, 'status' => SeatRequestStatus::Approved, 'commitment' => SeatRequestCommitment::EveryWeek]);
    Booking::factory()->create(['scheduled_trip_id' => $trip->id, 'passenger_user_id' => $this->pax->id, 'driver_profile_id' => $this->driverId, 'seat_request_id' => $weekly->id, 'status' => BookingStatus::Confirmed]);

    foreach ([SeatRequestStatus::Pending, SeatRequestStatus::Counteroffered] as $status) {
        SeatRequest::factory()->create(['passenger_user_id' => $this->pax->id, 'commute_offer_id' => CommuteOffer::factory()->published()->create()->id, 'status' => $status]);
    }

    SeatRequest::factory()->create(['passenger_user_id' => $this->pax->id, 'commute_offer_id' => CommuteOffer::factory()->published()->create()->id, 'status' => SeatRequestStatus::Waitlisted, 'commitment' => SeatRequestCommitment::EveryWeek, 'requested_days_mask' => 42]);
    CommuteDemand::factory()->create(['passenger_user_id' => $this->pax->id]);

    $data = overview($this->token);

    expect(array_keys($data))->toBe(['next', 'requests', 'waitingLists', 'watching', 'bookedThisWeek', 'needsYouCount'])
        ->and($data['next']['kind'])->toBe('booking')
        ->and($data['requests']['count'])->toBe(3)
        ->and($data['requests']['stack']['counts']['needsYou'])->toBe(1)
        ->and($data['requests']['top'])->toBeNull()
        ->and($data['waitingLists'][0]['weekdays'])->toBe(['sun', 'tue', 'thu'])
        ->and($data['waitingLists'][0]['seatRequestId'])->toBeString()
        ->and($data['waitingLists'][0]['card']['tag'])->toBe('WAITING')
        ->and($data['watching'])->toHaveCount(1)
        ->and($data['needsYouCount'])->toBe(1)
        ->and(test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/home')->json('data.needsYouCount'))->toBe($data['needsYouCount']);

    $thisWeek = $trip->trip_date->toDateString() <= now('Africa/Cairo')->addDays((5 - now('Africa/Cairo')->dayOfWeek + 7) % 7)->toDateString();

    expect($data['bookedThisWeek']['total'])->toBe($thisWeek ? 1 : 0);
});

it('gives the one request card when only one request waits (P-33)', function () {
    $requestId = SeatRequest::factory()->create(['passenger_user_id' => $this->pax->id, 'commute_offer_id' => CommuteOffer::factory()->published()->create()->id, 'status' => SeatRequestStatus::Pending])->id;

    $requests = overview($this->token)['requests'];

    expect($requests['count'])->toBe(1)
        ->and($requests['stack'])->toBeNull()
        ->and($requests['top']['kind'])->toBe('seat_request')
        ->and($requests['top']['id'])->toBe((string) $requestId)
        ->and($requests['top']['card']['tag'])->toBe('WAITING');
});

it('answers 304 to a matching ETag (A-11)', function () {
    $first = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/rides/overview')->assertOk();

    test()->flushHeaders()->withToken($this->token)->withHeaders(['If-None-Match' => $first->headers->get('ETag')])
        ->getJson('/api/v1/rides/overview')
        ->assertStatus(304);
});

it('tells past rides their outcome, the rating deadline and the warning (P-34)', function () {
    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->firstOrFail();
    $trip->forceFill(['departure_at' => now()->subDay(), 'trip_date' => now('Africa/Cairo')->subDay()->toDateString(), 'status' => 'completed'])->save();
    $done = Booking::factory()->create(['scheduled_trip_id' => $trip->id, 'passenger_user_id' => $this->pax->id, 'driver_profile_id' => $this->driverId, 'status' => BookingStatus::Completed]);
    $cancelled = Booking::factory()->create(['scheduled_trip_id' => ScheduledTrip::factory()->create(['departure_at' => now()->subDays(2), 'status' => 'completed'])->id, 'passenger_user_id' => $this->pax->id, 'status' => BookingStatus::CancelledByPassenger]);
    MemberWarning::factory()->create(['user_id' => $this->pax->id, 'booking_id' => $cancelled->id, 'kind' => WarningKind::LateCancel, 'fee_status' => WarningFeeStatus::None, 'disputed_at' => now()]);

    $rows = collect(test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/my-bookings?scope=past')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$done->id]['outcome'])->toBe('completed')
        ->and($rows[$done->id]['rateBy'])->not->toBeNull()
        ->and($rows[$done->id]['warning'])->toBeNull()
        ->and($rows[$cancelled->id]['outcome'])->toBe('cancelled_by_you')
        ->and($rows[$cancelled->id]['rateBy'])->toBeNull()
        ->and($rows[$cancelled->id]['warning'])->toBe(['kind' => 'late_cancel', 'feePiastres' => 0, 'status' => 'disputed']);
});
