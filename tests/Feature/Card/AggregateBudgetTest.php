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
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $vehicleId = Vehicle::sole()->id;

    $this->commuteIds = [];

    foreach (['07:00:00', '10:00:00', '14:00:00', '18:00:00'] as $arrival) {
        $id = readyCommute($this->driverToken, $vehicleId, [], ['promisedArrivalTime' => $arrival]);
        test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$id}/publish")->assertOk();
        $this->commuteIds[] = $id;
    }

    $trips = ScheduledTrip::query()->whereIn('commute_offer_id', $this->commuteIds)->orderBy('departure_at')->limit(8)->get();

    foreach (range(1, 30) as $n) {
        $trip = $trips[$n % $trips->count()];
        $rider = User::factory()->woman()->create();

        $request = SeatRequest::factory()->create([
            'passenger_user_id' => $rider->id,
            'commute_offer_id' => $trip->commute_offer_id,
            'scheduled_trip_id' => $trip->id,
            'status' => $n <= 25 ? SeatRequestStatus::Approved : SeatRequestStatus::Pending,
            'commitment' => SeatRequestCommitment::OneRide,
        ]);

        if ($n <= 25) {
            Booking::factory()->create([
                'scheduled_trip_id' => $trip->id,
                'passenger_user_id' => $rider->id,
                'driver_profile_id' => $this->driver->id,
                'seat_request_id' => $request->id,
                'status' => BookingStatus::Confirmed,
            ]);
        }
    }

    $this->paxToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->pax = User::query()->where('phone_e164', '+201112223344')->sole();

    $other = CommuteOffer::factory()->published()->count(3)->create();

    foreach ([SeatRequestStatus::Pending, SeatRequestStatus::Counteroffered, SeatRequestStatus::Waitlisted] as $i => $status) {
        SeatRequest::factory()->create([
            'passenger_user_id' => $this->pax->id,
            'commute_offer_id' => $other[$i]->id,
            'status' => $status,
            'commitment' => SeatRequestCommitment::EveryWeek,
            'requested_days_mask' => 62,
        ]);
    }

    $weekly = SeatRequest::factory()->create([
        'passenger_user_id' => $this->pax->id,
        'commute_offer_id' => $this->commuteIds[1],
        'status' => SeatRequestStatus::Approved,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => 62,
    ]);

    foreach (ScheduledTrip::query()->where('commute_offer_id', $this->commuteIds[1])->orderBy('departure_at')->limit(4)->get() as $trip) {
        Booking::factory()->create([
            'scheduled_trip_id' => $trip->id,
            'passenger_user_id' => $this->pax->id,
            'driver_profile_id' => $this->driver->id,
            'seat_request_id' => $weekly->id,
            'status' => BookingStatus::Confirmed,
        ]);
    }

    CommuteDemand::factory()->create(['passenger_user_id' => $this->pax->id]);
});

dataset('aggregate budgets', [
    'passenger home' => ['/api/v1/home', 'paxToken'],
    'driver home' => ['/api/v1/driver/home', 'driverToken'],
    'driver drives' => ['/api/v1/driver/drives', 'driverToken'],
    'rides overview' => ['/api/v1/rides/overview', 'paxToken'],
]);

it('stays within the aggregate query budget with realistic data', function (string $path, string $who) {
    test()->flushHeaders()->withToken($this->{$who})->getJson($path)->assertOk();

    $queries = QueryBudget::aggregateQueries(QueryBudget::capture(
        fn () => test()->flushHeaders()->withToken($this->{$who})->getJson($path)->assertOk()
    ));

    expect(count($queries))->toBeLessThanOrEqual(aggregateQueryBudget($path), implode("\n", array_column($queries, 'sql')));
})->with('aggregate budgets');

it('runs no unindexed full scan of a growing table', function (string $path, string $who) {
    $queries = QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->{$who})->getJson($path)->assertOk());

    expect(QueryBudget::unindexedFullScans($queries))->toBe([]);
})->with('aggregate budgets');
