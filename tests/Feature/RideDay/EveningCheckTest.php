<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Trip\Actions\EveningCheckAction;
use App\Domains\Trip\Models\MemberWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 30]);
    test()->travelTo(CarbonImmutable::parse('2026-10-14 10:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->where('trip_date', '2026-10-15')->sole();
    $this->paxToken = verifiedPassenger('01112223344');
    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, [
        'scheduledTripId' => $this->trip->id,
    ])->assertStatus(201)->json('data.id'));
});

function eveningPushes(NotificationType $type): array
{
    return OutboxEvent::query()->get()
        ->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === $type->value)
        ->values()
        ->all();
}

function departAtCairo(ScheduledTrip $trip, string $local): void
{
    $at = CarbonImmutable::parse($local, 'Africa/Cairo');

    Booking::query()->where('scheduled_trip_id', $trip->id)->update(['agreed_pickup_at' => null]);
    ScheduledTrip::query()->whereKey($trip->id)->update(['departure_at' => $at->utc(), 'departure_local' => $at->format('Y-m-d H:i:s')]);
}

it('asks once at 21:00 the evening before, and not before', function () {
    test()->travelTo(CarbonImmutable::parse('2026-10-14 20:50', 'Africa/Cairo'));
    app(EveningCheckAction::class)->sweep();

    expect(eveningPushes(NotificationType::EveningCheck))->toBeEmpty();

    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:05', 'Africa/Cairo'));
    app(EveningCheckAction::class)->sweep();
    app(EveningCheckAction::class)->sweep();

    $pushes = eveningPushes(NotificationType::EveningCheck);

    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->payload['data']['bookingId'])->toBe($this->bookingId)
        ->and($pushes[0]->payload['data'])->toHaveKey('freeUntilLocal')
        ->and($pushes[0]->dedupe_key)->toBe("evening_check:{$this->bookingId}")
        ->and(Booking::query()->find($this->bookingId)->evening_check_sent_at)->not->toBeNull();
});

it('words the line by whether skipping is still free', function () {
    departAtCairo($this->trip, '2026-10-15 07:00');
    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:05', 'Africa/Cairo'));
    app(EveningCheckAction::class)->sweep();

    expect(eveningPushes(NotificationType::EveningCheck)[0]->payload['wording'])->toBe('evening_check_late')
        ->and(eveningPushes(NotificationType::EveningCheck)[0]->payload['data']['skipIsFree'])->toBe('0');

    OutboxEvent::query()->delete();
    Booking::query()->whereKey($this->bookingId)->update(['evening_check_sent_at' => null]);
    departAtCairo($this->trip, '2026-10-15 17:00');
    app(EveningCheckAction::class)->sweep();

    expect(eveningPushes(NotificationType::EveningCheck)[0]->payload['wording'])->toBe('evening_check')
        ->and(eveningPushes(NotificationType::EveningCheck)[0]->payload['data']['freeUntilLocal'])->toBe('2026-10-15 05:00:00');
});

it('sends nothing for a cancelled or already answered day', function () {
    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/attendance", ['answer' => 'coming'])
        ->assertOk()
        ->assertJsonPath('data.id', $this->bookingId);

    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:05', 'Africa/Cairo'));
    app(EveningCheckAction::class)->sweep();

    expect(eveningPushes(NotificationType::EveningCheck))->toBeEmpty();

    Booking::query()->whereKey($this->bookingId)->update(['attendance_answer' => null, 'status' => BookingStatus::CancelledByPassenger->value]);
    app(EveningCheckAction::class)->sweep();

    expect(eveningPushes(NotificationType::EveningCheck))->toBeEmpty();
});

it('records coming, and skip cancels the day for free more than 12 hours ahead', function () {
    departAtCairo($this->trip, '2026-10-15 17:00');
    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:05', 'Africa/Cairo'));

    test()->withToken($this->paxToken)
        ->withHeader('Idempotency-Key', 'skip-1')
        ->postJson("/api/v1/bookings/{$this->bookingId}/skip")
        ->assertOk()
        ->assertJsonPath('data.status', 'CANCELLED_BY_PASSENGER')
        ->assertJsonPath('data.cancelledReason', 'declared_away')
        ->assertJsonPath('data.cancellationFeePiastres', 0);

    $booking = Booking::query()->find($this->bookingId);

    expect($booking->attendance_answer->value)->toBe('away')
        ->and(MemberWarning::query()->count())->toBe(0);
});

it('counts a skip under 12 hours as a late cancel', function () {
    departAtCairo($this->trip, '2026-10-15 07:00');
    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:05', 'Africa/Cairo'));

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/skip")
        ->assertOk();

    expect(MemberWarning::query()->where('kind', 'late_cancel')->count())->toBe(1);
});

it('refuses an answer for a day that is not booked', function () {
    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/attendance", ['answer' => 'away'])
        ->assertStatus(422);

    Booking::query()->whereKey($this->bookingId)->update(['status' => BookingStatus::CancelledByPassenger->value]);

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/attendance", ['answer' => 'coming'])
        ->assertStatus(409);
});

it('tells the driver at 22:00 how many are coming, away and not answered', function () {
    $second = verifiedPassenger('01112223355', device: 'pax-2');
    $secondBooking = approveSeat($this->driverToken, requestSeat($second, $this->commuteId, [
        'scheduledTripId' => $this->trip->id,
    ])->assertStatus(201)->json('data.id'));
    $third = verifiedPassenger('01112223366', device: 'pax-3');
    approveSeat($this->driverToken, requestSeat($third, $this->commuteId, [
        'scheduledTripId' => $this->trip->id,
    ])->assertStatus(201)->json('data.id'));

    departAtCairo($this->trip, '2026-10-15 17:00');
    test()->travelTo(CarbonImmutable::parse('2026-10-14 21:10', 'Africa/Cairo'));

    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/attendance", ['answer' => 'coming'])->assertOk();
    test()->withToken($second)->postJson("/api/v1/bookings/{$secondBooking}/skip")->assertOk();

    app(EveningCheckAction::class)->sweep();
    expect(eveningPushes(NotificationType::DriveTomorrow))->toBeEmpty();

    test()->travelTo(CarbonImmutable::parse('2026-10-14 22:01', 'Africa/Cairo'));
    app(EveningCheckAction::class)->sweep();
    app(EveningCheckAction::class)->sweep();

    $pushes = eveningPushes(NotificationType::DriveTomorrow);

    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->payload['data']['coming'])->toBe('1')
        ->and($pushes[0]->payload['data']['away'])->toBe('1')
        ->and($pushes[0]->payload['data']['noAnswer'])->toBe('1')
        ->and((int) $pushes[0]->payload['data']['collectPiastres'])->toBeGreaterThan(0);
});

it('tells the driver a rider can’t come when she skips on the ride day', function () {
    departAtCairo($this->trip, '2026-10-15 17:00');
    test()->travelTo(CarbonImmutable::parse('2026-10-15 09:00', 'Africa/Cairo'));

    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/skip")->assertOk();

    expect(eveningPushes(NotificationType::RiderCantComeToday))->toHaveCount(1)
        ->and(eveningPushes(NotificationType::BookingCancelled))->toBeEmpty();
});
