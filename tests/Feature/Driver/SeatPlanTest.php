<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->oldCar = Vehicle::sole();
    $this->commuteId = readyCommute($this->token, $this->oldCar->id);
    test()->flushHeaders()->withToken($this->token)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->offer = CommuteOffer::query()->findOrFail($this->commuteId);
    $this->newCar = Vehicle::factory()->create(['driver_profile_id' => $this->oldCar->driver_profile_id, 'is_active' => false, 'approved_seats' => 2, 'verification_status' => VehicleVerificationStatus::Approved, 'plate_number' => 'ن ص ر 4321']);

    $this->trips = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->get();
    $this->weekdays = $this->trips->map(fn (ScheduledTrip $trip) => Weekday::of($trip->trip_date)->value)->unique()->values();
    $this->full = $this->weekdays[0];
    $this->free = $this->weekdays[1];
});

function seatPlanRider(object $test, string $weekday, string $phone): SeatRequest
{
    $rider = User::factory()->woman()->create(['phone_e164' => $phone]);
    $request = SeatRequest::factory()->create([
        'passenger_user_id' => $rider->id,
        'commute_offer_id' => $test->commuteId,
        'status' => SeatRequestStatus::Approved,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => Weekday::from($weekday)->bit(),
    ]);

    foreach ($test->trips->filter(fn (ScheduledTrip $trip) => Weekday::of($trip->trip_date)->value === $weekday) as $trip) {
        Booking::factory()->create(['scheduled_trip_id' => $trip->id, 'passenger_user_id' => $rider->id, 'driver_profile_id' => $test->offer->driver_profile_id, 'seat_request_id' => $request->id, 'status' => BookingStatus::Confirmed]);
        $trip->increment('seats_taken');
    }

    return $request;
}

it('lays out the days a smaller car cannot carry, with who could move (D-36)', function () {
    foreach (['+201100000001', '+201100000002', '+201100000003'] as $phone) {
        seatPlanRider($this, $this->full, $phone);
    }

    $plan = test()->flushHeaders()->withToken($this->token)->getJson("/api/v1/driver/vehicles/{$this->newCar->id}/seat-plan")->assertOk()->json('data');

    expect($plan['seats'])->toBe(2)
        ->and($plan['days'])->toHaveCount(1)
        ->and($plan['days'][0])->toMatchArray(['commuteId' => $this->commuteId, 'weekday' => $this->full, 'over' => 1])
        ->and($plan['days'][0]['riders'])->toHaveCount(3)
        ->and($plan['days'][0]['riders'][0]['canMoveTo'])->toContain($this->free)
        ->and($plan['blocked'])->toBe([]);

    test()->flushHeaders()->withToken($this->token)->postJson("/api/v1/driver/vehicles/{$this->newCar->id}/activate")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'CAR_CHANGE_DROPS_RIDERS');
});

it('moves a chosen rider to a day with room, tells her, and she can keep her day (D-36, P-32)', function () {
    $moved = seatPlanRider($this, $this->full, '+201100000001');
    seatPlanRider($this, $this->full, '+201100000002');
    seatPlanRider($this, $this->full, '+201100000003');

    test()->flushHeaders()->withToken($this->token)->postJson("/api/v1/driver/vehicles/{$this->newCar->id}/activate", [
        'moves' => [['membershipId' => $moved->id, 'toWeekday' => $this->free]],
    ])->assertOk();

    expect($this->offer->fresh()->vehicle_id)->toBe($this->newCar->id)
        ->and(Booking::query()->where('seat_request_id', $moved->id)->where('status', BookingStatus::Confirmed->value)->with('scheduledTrip')->get()->every(fn (Booking $booking) => Weekday::of($booking->scheduledTrip->trip_date)->value === $this->free))->toBeTrue();

    $push = Notification::query()->where('user_id', $moved->passenger_user_id)->where('type', 'seat_moved')->where('channel', 'in_app')->sole();
    $token = test()->flushHeaders();
    $passenger = User::query()->findOrFail($moved->passenger_user_id);

    expect(test()->actingAs($passenger, 'sanctum')->getJson("/api/v1/bookings/{$push->data['bookingId']}")->assertOk()->json('data.seatMove'))
        ->toBe(['fromWeekday' => $this->full, 'toWeekday' => $this->free, 'declinable' => true]);

    test()->actingAs($passenger, 'sanctum')->postJson("/api/v1/bookings/{$push->data['bookingId']}/seat-move/decline")->assertOk()->assertJsonPath('data.weekday', $this->full);

    expect(Booking::query()->where('seat_request_id', $moved->id)->where('status', BookingStatus::Confirmed->value)->with('scheduledTrip')->get()->every(fn (Booking $booking) => Weekday::of($booking->scheduledTrip->trip_date)->value === $this->full))->toBeTrue()
        ->and(CommuteVehicleSchedule::query()->where('commute_offer_id', $this->commuteId)->where('weekday', $this->full)->value('vehicle_id'))->toBe($this->oldCar->id);
});

it('keeps the old car on a weekday until a date so nobody loses a seat', function () {
    foreach (['+201100000001', '+201100000002', '+201100000003'] as $phone) {
        seatPlanRider($this, $this->full, $phone);
    }

    $until = $this->trips->last()->trip_date->toDateString();

    test()->flushHeaders()->withToken($this->token)->postJson("/api/v1/driver/vehicles/{$this->newCar->id}/activate", [
        'keepOldCar' => [['commuteId' => $this->commuteId, 'weekday' => $this->full, 'untilDate' => $until]],
    ])->assertOk();

    expect(CommuteVehicleSchedule::query()->where('commute_offer_id', $this->commuteId)->count())->toBe(2)
        ->and(Booking::query()->where('status', BookingStatus::Confirmed->value)->count())->toBe($this->trips->filter(fn (ScheduledTrip $trip) => Weekday::of($trip->trip_date)->value === $this->full)->count() * 3);
});

it('tells her the car she rides in until a date and the one after it, and marks her first ride in the new car (P-32)', function () {
    $request = seatPlanRider($this, $this->full, '+201100000001');
    seatPlanRider($this, $this->full, '+201100000002');
    $fullTrips = $this->trips->filter(fn (ScheduledTrip $trip) => Weekday::of($trip->trip_date)->value === $this->full)->values();
    $until = $fullTrips->first()->trip_date->toDateString();

    test()->flushHeaders()->withToken($this->token)->postJson("/api/v1/driver/vehicles/{$this->newCar->id}/activate", [
        'keepOldCar' => [['commuteId' => $this->commuteId, 'weekday' => $this->full, 'untilDate' => $until]],
    ])->assertOk();

    $passenger = User::query()->findOrFail($request->passenger_user_id);
    $firstBooking = Booking::query()->where('seat_request_id', $request->id)->where('scheduled_trip_id', $fullTrips->first()->id)->sole();
    $vehicle = test()->actingAs($passenger, 'sanctum')->getJson("/api/v1/bookings/{$firstBooking->id}")->assertOk()->json('data.vehicle');

    expect($vehicle['untilDate'])->toBe($until)
        ->and($vehicle['nextVehicle'])->toMatchArray(['make' => $this->newCar->make, 'model' => $this->newCar->model, 'fromDate' => CarbonImmutable::parse($until)->addDay()->toDateString()])
        ->and($firstBooking->fresh()->vehicle_changed_at)->toBeNull();

    if ($fullTrips->count() > 1) {
        $onNewCar = Booking::query()->where('seat_request_id', $request->id)->where('scheduled_trip_id', $fullTrips[1]->id)->sole();
        $view = test()->actingAs($passenger, 'sanctum')->getJson("/api/v1/bookings/{$onNewCar->id}")->assertOk()->json('data');

        expect($onNewCar->vehicle_changed_at)->not->toBeNull()
            ->and($view['card']['reason'])->toBe('new_car')
            ->and($view['vehicle']['make'])->toBe($this->newCar->make)
            ->and($view['vehicle']['nextVehicle'])->toBeNull();
    }
});
