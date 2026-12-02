<?php

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 30]);
    test()->travelTo(CarbonImmutable::parse('2026-10-14 10:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->paxToken = verifiedPassenger('01112223344');
});

function deadlineTripOn(string $date): ScheduledTrip
{
    return ScheduledTrip::query()->where('trip_date', $date)->sole();
}

function deadlineCairoUtc(string $local): string
{
    return CarbonImmutable::parse($local, 'Africa/Cairo')->utc()->toIso8601String();
}

it('answers by 8 PM the evening before a ride tomorrow', function () {
    $request = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-15')->id])
        ->assertStatus(201)->json('data');

    expect($request['answerBy'])->toBe(deadlineCairoUtc('2026-10-14 20:00'))
        ->and($request['answerByLocal'])->toBe('2026-10-14 20:00:00');
});

it('answers within 24 hours when the ride is further away', function () {
    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-18')->id])
        ->assertStatus(201)->assertJsonPath('data.answerBy', deadlineCairoUtc('2026-10-15 10:00'));
});

it('gives a request sent after that evening two hours', function () {
    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:00', 'Africa/Cairo'));

    requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-15')->id])
        ->assertStatus(201)->assertJsonPath('data.answerBy', deadlineCairoUtc('2026-10-14 23:00'));
});

it('takes the first weekday of a weekly request whose pickup is more than 30 minutes away', function () {
    requestSeat($this->paxToken, $this->commuteId, [
        'commitment' => 'every_week',
        'requestedDaysMask' => DaysMask::fromDays([DaysMask::SUNDAY])->value,
    ])->assertStatus(201)->assertJsonPath('data.answerBy', deadlineCairoUtc('2026-10-15 10:00'));

    expect(SeatRequest::sole()->expires_at->toIso8601String())->toBe(deadlineCairoUtc('2026-10-15 10:00'));
});

it('takes a request minutes before the pickup, answered by the pickup', function () {
    deadlineTripOn('2026-10-15')->forceFill(['departure_at' => now()->addMinutes(20)])->save();

    requestSeat($this->paxToken, $this->commuteId, [
        'scheduledTripId' => deadlineTripOn('2026-10-15')->id,
        'pickup' => ['lat' => 30.0594, 'lng' => 31.4913, 'label' => 'Rehab Gate 2'],
    ])
        ->assertStatus(201)->assertJsonPath('data.answerBy', deadlineCairoUtc('2026-10-14 10:20'));
});

it('expires an unanswered request with endedAt and one push', function () {
    $id = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-15')->id])->json('data.id');

    test()->travelTo(CarbonImmutable::parse('2026-10-14 20:01', 'Africa/Cairo'));
    $this->artisan('requests:expire')->assertSuccessful();
    $this->artisan('requests:expire')->assertSuccessful();

    $request = SeatRequest::query()->findOrFail($id);
    $pushes = OutboxEvent::query()->get()->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === NotificationType::SeatRequestExpired->value);

    expect($request->status)->toBe(SeatRequestStatus::Expired)
        ->and($request->ended_at)->not->toBeNull()
        ->and($pushes)->toHaveCount(1)
        ->and($pushes->first()->payload['data'])->toHaveKeys(['alternativesCount', 'alternativesAroundLocal']);

    test()->flushHeaders()->withToken($this->paxToken)->getJson("/api/v1/seat-requests/{$id}")
        ->assertJsonPath('data.status', 'EXPIRED')
        ->assertJsonPath('data.endedAt', $request->ended_at->toIso8601String());
});

it('never expires a place on the waiting list', function () {
    $trip = deadlineTripOn('2026-10-15');
    $trip->forceFill(['seats_taken' => $trip->seats_total])->save();
    $id = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => $trip->id])->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/waitlist")
        ->assertOk()->assertJsonPath('data.answerBy', null);

    test()->travelTo(CarbonImmutable::parse('2026-10-14 23:00', 'Africa/Cairo'));
    $this->artisan('requests:expire')->assertSuccessful();

    expect(SeatRequest::query()->findOrFail($id)->status)->toBe(SeatRequestStatus::Waitlisted);
});

it('refuses a late approve', function () {
    $id = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-18')->id])->json('data.id');

    test()->travelTo(CarbonImmutable::parse('2026-10-15 10:01', 'Africa/Cairo'));

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/approve")
        ->assertStatus(409)->assertJsonPath('error.code', 'SEAT_REQUEST_NOT_PENDING');
});

it('moves the clock to her when the driver suggests a pickup', function () {
    $id = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-18')->id])->json('data.id');

    test()->travelTo(CarbonImmutable::parse('2026-10-15 09:00', 'Africa/Cairo'));

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$id}/counteroffer", [
        'pickup' => ['lat' => 30.0630, 'lng' => 31.3300, 'label' => 'Petrol station'],
    ])->assertOk()->assertJsonPath('data.answerBy', deadlineCairoUtc('2026-10-16 09:00'));
});

it('expires a request now from the testing call', function () {
    config(['rafeeq.testing.api' => true]);
    $id = requestSeat($this->paxToken, $this->commuteId, ['scheduledTripId' => deadlineTripOn('2026-10-18')->id])->json('data.id');

    test()->flushHeaders()->withToken($this->paxToken)->postJson("/api/v1/testing/seat-requests/{$id}/expire-now")
        ->assertOk()->assertJsonPath('data.status', 'EXPIRED');
});
