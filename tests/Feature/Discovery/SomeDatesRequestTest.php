<?php

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->token = verifiedPassenger('01112223344');
    $this->trips = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->limit(3)->get();
});

it('asks once for some dates, and the driver books the free ones and waitlists the full one (Q-2)', function () {
    $full = $this->trips[1];
    $full->forceFill(['seats_taken' => $full->seats_total])->save();
    $dates = $this->trips->map(fn (ScheduledTrip $trip) => $trip->trip_date->toDateString())->all();

    $request = requestSeat($this->token, $this->commuteId, ['dates' => $dates])->assertStatus(201)->json('data');

    expect($request['commitment'])->toBe('one_ride')
        ->and($request['dates'])->toBe($dates)
        ->and(SeatRequest::query()->count())->toBe(1);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$request['id']}/approve")->assertSuccessful();

    expect(Booking::query()->pluck('scheduled_trip_id')->sort()->values()->all())->toBe(collect([$this->trips[0]->id, $this->trips[2]->id])->sort()->values()->all())
        ->and(SeatRequest::query()->where('status', SeatRequestStatus::Waitlisted->value)->where('scheduled_trip_id', $full->id)->exists())->toBeTrue();
});

it('refuses more than five dates', function () {
    $dates = collect(range(0, 5))->map(fn (int $i) => now('Africa/Cairo')->addDays($i + 1)->toDateString())->all();

    requestSeat($this->token, $this->commuteId, ['dates' => $dates])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'TOO_MANY_DATES');
});
