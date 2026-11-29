<?php

use App\Domains\Booking\Actions\CancelBookingAction;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtEntry;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/**
 * @return array{driverToken: string, going: string, return: string}
 */
function msPair(int $seats = 3): array
{
    $token = approvedDriver();
    $going = createCommute($token, Vehicle::sole()->id, ['seatsTotal' => $seats])->assertStatus(201)->json('data.id');
    saveRoute($token, $going)->assertOk();

    test()->flushHeaders()->withToken($token)->patchJson("/api/v1/commutes/{$going}", [
        'daysMask' => 127,
        'going' => ['arriveByLocal' => '08:00'],
        'return' => ['enabled' => true, 'leaveAtLocal' => '17:00'],
        'seats' => $seats,
    ])->assertOk();

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$going}/publish")->assertOk();

    return [
        'driverToken' => $token,
        'going' => $going,
        'return' => (string) CommuteOffer::query()->where('return_of_commute_id', $going)->sole()->id,
    ];
}

function msTrip(string $commuteId, int $nth = 0): ScheduledTrip
{
    return ScheduledTrip::query()->where('commute_offer_id', $commuteId)->orderBy('trip_date')->skip($nth)->firstOrFail();
}

function msTripOnDate(string $commuteId, string $date): ScheduledTrip
{
    return ScheduledTrip::query()->where('commute_offer_id', $commuteId)->whereDate('trip_date', $date)->firstOrFail();
}

function msBook(string $driverToken, string $paxToken, string $commuteId, string $tripId): string
{
    $back = CommuteOffer::query()->whereKey($commuteId)->value('return_of_commute_id') !== null;
    $points = $back ? [
        'pickup' => ['lat' => 30.0684, 'lng' => 31.1015, 'label' => 'Mehwar, Sheikh Zayed'],
        'dropoff' => ['lat' => 30.0624, 'lng' => 31.3614, 'label' => 'Ring Road, Rehab exit'],
    ] : [];

    return approveSeat($driverToken, requestSeat($paxToken, $commuteId, ['scheduledTripId' => $tripId, ...$points])->assertStatus(201)->json('data.id'));
}

function msLeaveIn(string $tripId, int $minutes): void
{
    $at = CarbonImmutable::now()->addMinutes($minutes);

    Booking::query()->where('scheduled_trip_id', $tripId)->update(['agreed_pickup_at' => null]);
    ScheduledTrip::query()->whereKey($tripId)->update(['departure_at' => $at, 'departure_local' => $at->setTimezone('Africa/Cairo')]);
}

function msDriverFees(): int
{
    return (int) DebtEntry::query()
        ->where('side', DebtSide::Driver->value)
        ->where('type', DebtEntryType::Fee->value)
        ->sum('amount_piastres');
}

function driverCancelsBooking(string $bookingId, ?string $reason = null): Booking
{
    $booking = Booking::query()->findOrFail($bookingId);

    return app(CancelBookingAction::class)->byDriver($booking, (string) $booking->driver_profile_id, $reason ?? 'driver_cancelled');
}

function cancelTripDay(string $driverToken, string $tripId, string $legs = 'both'): TestResponse
{
    $trip = ScheduledTrip::query()->findOrFail($tripId);
    $response = test()->withToken($driverToken)->postJson("/api/v1/commutes/{$trip->commute_offer_id}/days/{$trip->trip_date->toDateString()}/cancel", ['legs' => $legs]);

    if ($response->isOk()) {
        passUndoWindow();
    }

    return $response;
}

function pauseToday(string $driverToken, string $commuteId): TestResponse
{
    return test()->withToken($driverToken)->postJson("/api/v1/commutes/{$commuteId}/pause", [
        'from' => CarbonImmutable::now('Africa/Cairo')->toDateString(),
    ]);
}
