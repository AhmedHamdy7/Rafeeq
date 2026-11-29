<?php

use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Models\Notification;

/**
 * Feature 02 v3: "vehicle replacement = new **re-verification request**; no multi-vehicle
 * switching. Keep old history; **prevent new driving on unapproved replacement**. Existing commute
 * vehicle associations need integrity checks."
 *
 * 🔴 Feature 03 v5 (2026-10-18) decides what happens to the seats, and it **reverses** the product
 * decision of 2026-10-16 that this file used to assert: confirmed future bookings are now
 * CANCELLED, not kept, and the displaced riders go onto preserved waiting lists.
 *
 * 🔴 What this file does NOT need to test, because reading the code first showed it was already
 * handled: a commute is bound to a specific `vehicle_id`, and `usableVehicle()` is re-run at both
 * publish and trip start. So an unapproved car can never be silently substituted into a journey —
 * the run refuses instead. The gap was narrower and more boring: activation let a driver take her
 * own working commutes offline with one tap and tell nobody.
 */
function secondVehicleFor(string $token, bool $approved): Vehicle
{
    test()->withToken($token)->postJson('/api/v1/driver/vehicles', [
        'make' => 'Kia', 'model' => 'Cerato', 'year' => 2021, 'colour' => 'white',
        'plateNumber' => 'ق ن ر 7788', 'seats' => 5,
        'transmission' => 'automatic', 'fuelType' => 'petrol',
    ])->assertStatus(201);

    $vehicle = Vehicle::query()->where('plate_number', 'ق ن ر 7788')->sole();

    if ($approved) {
        $vehicle->forceFill([
            'verification_status' => VehicleVerificationStatus::Approved->value,
            // The car review (F2-6): the same 3 seats as the car it replaces.
            'approved_seats' => 3,
        ])->save();
    }

    return $vehicle->refresh();
}

/**
 * 🔒 The fix. v3: "prevent new driving on unapproved replacement."
 */
it('refuses to activate a vehicle no reviewer has approved', function () {
    $driverToken = approvedDriver();
    $replacement = secondVehicleFor($driverToken, approved: false);

    $before = Vehicle::query()->where('is_active', true)->sole();

    test()->withToken($driverToken)
        ->postJson("/api/v1/driver/vehicles/{$replacement->getKey()}/activate")
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VEHICLE_NOT_ALLOWED');

    // And nothing moved: her working car is still the active one.
    expect(Vehicle::query()->where('is_active', true)->sole()->getKey())->toBe($before->getKey())
        ->and($replacement->refresh()->is_active)->toBeFalse();
});

it('moves her commutes onto an approved replacement and keeps the old vehicle as history', function () {
    $driverToken = approvedDriver();
    $vehicleId = test()->withToken($driverToken)->getJson('/api/v1/driver/vehicles')->json('data.0.id');
    $commuteId = readyCommute($driverToken, $vehicleId);
    test()->withToken($driverToken)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();

    $replacement = secondVehicleFor($driverToken, approved: true);

    test()->withToken($driverToken)
        ->postJson("/api/v1/driver/vehicles/{$replacement->getKey()}/activate")
        ->assertOk();

    expect(CommuteOffer::findOrFail($commuteId)->vehicle_id)->toBe($replacement->getKey())
        // 🔴 Kept, not deleted. The old car is what carried every completed journey, and its
        // documents are the evidence that it was allowed to.
        ->and(Vehicle::query()->whereKey($vehicleId)->exists())->toBeTrue()
        ->and(Vehicle::findOrFail($vehicleId)->is_active)->toBeFalse();
});

it('keeps every booking when she changes her car and tells each rider once (BC-7)', function () {
    $driverToken = approvedDriver();
    $vehicleId = test()->withToken($driverToken)->getJson('/api/v1/driver/vehicles')->json('data.0.id');
    $commuteId = readyCommute($driverToken, $vehicleId);
    test()->withToken($driverToken)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();

    $paxToken = verifiedPassenger('01099887766');
    $tripId = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail()->id;
    $requestId = requestSeat($paxToken, $commuteId, ['scheduledTripId' => $tripId])->assertStatus(201)->json('data.id');
    $bookingId = approveSeat($driverToken, $requestId);

    $replacement = secondVehicleFor($driverToken, approved: true);

    test()->withToken($driverToken)->postJson("/api/v1/driver/vehicles/{$replacement->getKey()}/activate")->assertOk();
    passUndoWindow();

    expect(test()->withToken($paxToken)->getJson("/api/v1/bookings/{$bookingId}")->assertOk()->json('data.status'))->toBe('CONFIRMED')
        ->and(ScheduledTrip::findOrFail($tripId)->seats_taken)->toBe(1)
        ->and(CommuteOffer::findOrFail($commuteId)->vehicle_id)->toBe($replacement->getKey())
        ->and(SeatRequest::findOrFail($requestId)->status)->toBe(SeatRequestStatus::Approved)
        ->and(Notification::query()->where('type', 'vehicle_changing')->where('channel', 'in_app')->count())->toBe(1)
        ->and(Notification::query()->where('type', 'vehicle_replaced_seat_cancelled')->count())->toBe(0)
        ->and(SeatOffer::query()->where('status', SeatOfferStatus::Open->value)->count())->toBe(0);
});

it('refuses a car with fewer seats than a booked day holds, and changes nothing', function () {
    $driverToken = approvedDriver();
    $vehicleId = test()->withToken($driverToken)->getJson('/api/v1/driver/vehicles')->json('data.0.id');
    $commuteId = readyCommute($driverToken, $vehicleId);
    test()->withToken($driverToken)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();

    $tripId = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail()->id;
    ScheduledTrip::query()->whereKey($tripId)->update(['seats_taken' => 3]);

    $replacement = secondVehicleFor($driverToken, approved: true);
    $replacement->forceFill(['approved_seats' => 2])->save();

    test()->withToken($driverToken)->postJson("/api/v1/driver/vehicles/{$replacement->getKey()}/activate")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'CAR_CHANGE_DROPS_RIDERS')
        ->assertJsonPath('error.fields.over.0', '1');

    expect(CommuteOffer::findOrFail($commuteId)->vehicle_id)->toBe($vehicleId)
        ->and($replacement->refresh()->is_active)->toBeFalse();
});

/**
 * 🔴 The edge case that would otherwise leave a commute advertising more seats than the car has.
 */
it('refuses the whole swap when the replacement has too few seats for a live commute', function () {
    $driverToken = approvedDriver();
    $vehicleId = test()->withToken($driverToken)->getJson('/api/v1/driver/vehicles')->json('data.0.id');

    // Four approved seats on the original car, all offered.
    Vehicle::findOrFail($vehicleId)->forceFill(['approved_seats' => 4])->save();
    $commuteId = readyCommute($driverToken, $vehicleId, ['seatsTotal' => 4]);
    test()->withToken($driverToken)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();

    test()->withToken($driverToken)->postJson('/api/v1/driver/vehicles', [
        'make' => 'Fiat', 'model' => '500', 'year' => 2022, 'colour' => 'red',
        'plateNumber' => 'ط ح س 1122', 'seats' => 3,
        'transmission' => 'manual', 'fuelType' => 'petrol',
    ])->assertStatus(201);

    $small = Vehicle::query()->where('plate_number', 'ط ح س 1122')->sole();
    $small->forceFill(['verification_status' => VehicleVerificationStatus::Approved->value, 'approved_seats' => 3])->save();

    // C-3: the replacement's APPROVED seats are what the commute is checked against.
    test()->withToken($driverToken)
        ->postJson("/api/v1/driver/vehicles/{$small->getKey()}/activate")
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'COMMUTE_SEATS_EXCEED_APPROVED')
        ->assertJsonPath('error.fields.approvedSeats.0', '3');

    /*
     * Nothing half-applied. The alternative to refusing is cancelling a booked seat, which the
     * product decision rules out, or leaving the commute pointing at an inactive car, which breaks
     * it silently — so the driver finds out now, while she can still choose.
     */
    expect(CommuteOffer::findOrFail($commuteId)->vehicle_id)->toBe($vehicleId)
        ->and(Vehicle::findOrFail($vehicleId)->is_active)->toBeTrue()
        ->and($small->refresh()->is_active)->toBeFalse();
});

it('approves a replacement car through the testing call, after which it can be activated', function () {
    config(['rafeeq.testing.api' => true]);
    $driverToken = approvedDriver();
    $replacement = secondVehicleFor($driverToken, approved: false);

    test()->withToken($driverToken)
        ->postJson("/api/v1/testing/driver/vehicles/{$replacement->getKey()}/approve")
        ->assertOk()
        ->assertJsonPath('data.verificationStatus', 'APPROVED')
        ->assertJsonPath('data.isActive', false);

    test()->withToken($driverToken)
        ->postJson("/api/v1/driver/vehicles/{$replacement->getKey()}/activate")
        ->assertOk();

    expect($replacement->refresh()->is_active)->toBeTrue()
        ->and(Notification::query()->where('type', 'driver_item_approved')->where('data->vehicleId', $replacement->getKey())->exists())->toBeTrue();
});

it('rejects a replacement car through the testing call, leaving the driver approved', function () {
    config(['rafeeq.testing.api' => true]);
    $driverToken = approvedDriver();
    $replacement = secondVehicleFor($driverToken, approved: false);

    test()->withToken($driverToken)
        ->postJson("/api/v1/testing/driver/vehicles/{$replacement->getKey()}/reject", ['reason' => 'Plate does not match the registration.'])
        ->assertOk()
        ->assertJsonPath('data.verificationStatus', 'REJECTED')
        ->assertJsonPath('data.rejectedItem', 'vehicle_details');

    expect($replacement->refresh()->driverProfile->status->value)->toBe('approved');

    test()->withToken($driverToken)
        ->postJson("/api/v1/testing/driver/vehicles/{$replacement->getKey()}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VEHICLE_NOT_ALLOWED');
});

it('refuses the vehicle testing calls when the testing API is off', function () {
    config(['rafeeq.testing.api' => false]);
    $driverToken = approvedDriver();
    $replacement = secondVehicleFor($driverToken, approved: false);

    test()->withToken($driverToken)
        ->postJson("/api/v1/testing/driver/vehicles/{$replacement->getKey()}/approve")
        ->assertNotFound();
});
