<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Trip\Actions\SendTripRemindersAction;
use App\Domains\Trip\Models\NavigationStop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
    $this->secondToken = verifiedPassenger('01112223355', device: 'pax-2');
    $this->secondBookingId = approveSeat($this->driverToken, requestSeat($this->secondToken, $this->commuteId, [
        'scheduledTripId' => $this->trip->id,
        'pickup' => ['lat' => 30.0640, 'lng' => 31.3000, 'label' => 'Rehab Mall 2'],
    ])->assertStatus(201)->json('data.id'));
});

function drivePushes(NotificationType $type): array
{
    return OutboxEvent::query()->get()
        ->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === $type->value)
        ->values()
        ->all();
}

function plan(string $token, string $tripId): array
{
    return test()->withToken($token)->getJson("/api/v1/driver/trips/{$tripId}/plan")->assertOk()->json('data');
}

it('shows the drive plan with stops in order, riders, money and a maps link', function () {
    $plan = plan($this->driverToken, $this->trip->id);

    expect($plan['leg'])->toBe('going')
        ->and($plan)->toHaveKeys(['leaveAt', 'leaveAtLocal', 'leaveInMinutes', 'traffic', 'stops', 'arriveByLocal', 'collectPiastres', 'seatsCollectPiastres', 'keepPiastres', 'feePiastres', 'next', 'googleMapsUrl', 'planVersion', 'card', 'skipped'])
        ->and($plan['card']['tag'])->toBe('BOOKED')
        ->and($plan['stops'][0]['kind'])->toBe('start')
        ->and(end($plan['stops'])['kind'])->toBe('end');

    $riders = collect($plan['stops'])->flatMap(fn (array $stop): array => $stop['riders']);
    $price = (int) Booking::query()->find($this->bookingId)->price_snapshot_piastres;
    $share = (int) Booking::query()->find($this->bookingId)->driver_amount_snapshot_piastres;

    expect($riders->pluck('bookingId')->sort()->values()->all())->toBe(collect([$this->bookingId, $this->secondBookingId])->sort()->values()->all())
        ->and($riders->first())->toHaveKeys(['firstName', 'commitment', 'attendance', 'owedPiastres', 'owedFromDate'])
        ->and($plan['seatsCollectPiastres'])->toBe(2 * $price)
        ->and($plan['collectPiastres'])->toBe(2 * $price)
        ->and($plan['keepPiastres'])->toBe(2 * $share);

    $points = collect($plan['stops'])->map(fn (array $stop): string => number_format($stop['lat'], 6, '.', '').','.number_format($stop['lng'], 6, '.', ''));
    parse_str((string) parse_url($plan['googleMapsUrl'], PHP_URL_QUERY), $query);

    expect($query['origin'])->toBe($points->first())
        ->and($query['destination'])->toBe($points->last())
        ->and($query['waypoints'])->toBe($points->slice(1, -1)->implode('|'));
});

it('caches the plan by plan version and moves the version on one change', function () {
    $first = plan($this->driverToken, $this->trip->id);

    DB::enableQueryLog();
    plan($this->driverToken, $this->trip->id);
    $cachedQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($cachedQueries)->toBeLessThanOrEqual(8);

    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/attendance", ['answer' => 'coming'])->assertOk();

    $second = plan($this->driverToken, $this->trip->id);
    $rider = collect($second['stops'])->flatMap(fn (array $stop): array => $stop['riders'])->firstWhere('bookingId', $this->bookingId);

    expect($second['planVersion'])->toBe($first['planVersion'] + 1)
        ->and($rider['attendance'])->toBe('coming');
});

it('drops a rider who can’t come from the stops, the cash and the times', function () {
    $before = plan($this->driverToken, $this->trip->id);
    $price = (int) Booking::query()->find($this->secondBookingId)->price_snapshot_piastres;

    test()->withToken($this->secondToken)->postJson("/api/v1/bookings/{$this->secondBookingId}/skip")->assertOk();

    $after = plan($this->driverToken, $this->trip->id);
    $riders = collect($after['stops'])->flatMap(fn (array $stop): array => $stop['riders'])->pluck('bookingId')->all();

    expect($riders)->toBe([$this->bookingId])
        ->and($after['collectPiastres'])->toBe($before['collectPiastres'] - $price)
        ->and(collect($after['stops'])->pluck('label'))->not->toContain('Rehab Mall 2')
        ->and($after['skipped'])->toHaveCount(1)
        ->and($after['skipped'][0])->toMatchArray(['bookingId' => $this->secondBookingId, 'label' => 'Rehab Mall 2'])
        ->and($after['skipped'][0])->toHaveKeys(['firstName', 'lat', 'lng', 'plannedLocal'])
        ->and($before['skipped'])->toBe([]);
});

it('previews running late per rider, tells riders, adds up to the cap and counts one late drive', function () {
    $preview = test()->withToken($this->driverToken)
        ->getJson("/api/v1/trips/{$this->trip->id}/running-late-preview?minutes=10")
        ->assertOk()->json('data');

    expect($preview['riders'])->toHaveCount(2)
        ->and($preview['riders'][0])->toHaveKeys(['firstName', 'stopLabel', 'newPickupLocal'])
        ->and($preview['lateByMinutes'])->toBe(10)
        ->and($preview['countsAsLateDrive'])->toBeTrue();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->trip->id}/running-late", ['minutes' => 10])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->trip->id}/running-late", ['minutes' => 15])->assertOk()
        ->assertJsonPath('data.lateByMinutes', 25);

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->trip->id}/running-late", ['minutes' => 10])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'RUNNING_LATE_CAP');

    expect(ScheduledTrip::query()->find($this->trip->id)->running_late_minutes)->toBe(25)
        ->and(drivePushes(NotificationType::DriverRunningLate))->toHaveCount(4)
        ->and(ReliabilityEvent::query()->where('kind', ReliabilityEventKind::DriverLate->value)->count())->toBe(1);

    $booking = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->assertOk()->json('data');

    expect($booking['runningLate']['minutes'])->toBe(25)
        ->and($booking['runningLate']['newPickupLocal'])->not->toBeNull();
});

it('refuses running late once every rider is picked up', function () {
    NavigationStop::query()->where('scheduled_trip_id', $this->trip->id)->where('kind', 'passenger_pickup')->update(['reached_at' => now()]);
    plan($this->driverToken, $this->trip->id);
    NavigationStop::query()->where('scheduled_trip_id', $this->trip->id)->where('kind', 'passenger_pickup')->update(['reached_at' => now()]);

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->trip->id}/running-late", ['minutes' => 5])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'RUNNING_LATE_TOO_LATE');
});

it('lets a rider cancel for free when the driver runs late, and it counts against him', function () {
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->trip->id}/running-late", ['minutes' => 15])->assertOk();

    test()->travelTo(CarbonImmutable::parse('2026-10-15 07:00', 'Africa/Cairo'));

    test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}/cancel-preview")
        ->assertOk()
        ->assertJsonPath('data.reason', 'driver_running_late')
        ->assertJsonPath('data.feePiastres', 0)
        ->assertJsonPath('data.warning', false);

    test()->withToken($this->paxToken)->patchJson("/api/v1/bookings/{$this->bookingId}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'EXITED_DUE_TO_DRIVER_DELAY')
        ->assertJsonPath('data.cancelledReason', 'driver_running_late');

    expect(DebtEntry::query()->where('idempotency_key', "driver_late:{$this->bookingId}")->exists())->toBeTrue()
        ->and(ReliabilityEvent::query()->where('kind', ReliabilityEventKind::DriverLateCausedExit->value)->count())->toBe(0)
        ->and(ReliabilityEvent::query()->where('kind', ReliabilityEventKind::DriverLate->value)->count())->toBe(1);
});

it('sends leave-now once at pickup minus walk minus buffer, and moves with the ETA', function () {
    plan($this->driverToken, $this->trip->id);
    $hers = NavigationStop::query()->where('booking_id', $this->bookingId)->where('kind', 'passenger_pickup')->sole();
    $pickup = CarbonImmutable::instance($hers->eta_at);

    test()->travelTo($pickup->subMinutes(10));
    app(SendTripRemindersAction::class)->sweep();
    expect(drivePushes(NotificationType::LeaveNow))->toBeEmpty();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->trip->id}/running-late", ['minutes' => 5])->assertOk();

    test()->travelTo($pickup->subMinutes(1));
    app(SendTripRemindersAction::class)->sweep();
    expect(collect(drivePushes(NotificationType::LeaveNow))->pluck('payload.data.bookingId')->all())->not->toContain($this->bookingId);

    test()->travelTo($pickup->addMinutes(3));
    app(SendTripRemindersAction::class)->sweep();
    app(SendTripRemindersAction::class)->sweep();

    $mine = collect(drivePushes(NotificationType::LeaveNow))->filter(fn (OutboxEvent $event): bool => $event->payload['data']['bookingId'] === $this->bookingId);

    expect($mine)->toHaveCount(1)
        ->and(Booking::query()->find($this->bookingId)->leave_now_sent_at)->not->toBeNull();
});

it('sends the driver one leave reminder instead of trip_starts_soon', function () {
    $departure = CarbonImmutable::instance($this->trip->departure_at);

    test()->travelTo($departure->subMinutes(20));
    app(SendTripRemindersAction::class)->sweep();
    expect(drivePushes(NotificationType::LeaveNowDriver))->toBeEmpty();

    test()->travelTo($departure->subMinutes(14));
    app(SendTripRemindersAction::class)->sweep();
    test()->travelTo($departure->subMinutes(5));
    app(SendTripRemindersAction::class)->sweep();

    $driverId = (string) ScheduledTrip::query()->find($this->trip->id)->commuteOffer->driver_profile_id;
    $driverSoon = collect(drivePushes(NotificationType::TripStartsSoon))->filter(fn (OutboxEvent $event): bool => $event->payload['userId'] === $driverId);

    expect(drivePushes(NotificationType::LeaveNowDriver))->toHaveCount(1)
        ->and($driverSoon)->toBeEmpty()
        ->and(drivePushes(NotificationType::LeaveNowDriver)[0]->payload['params']['riders'])->not->toBe('');
});

it('names where the next run of the day starts from', function () {
    $laterId = readyCommute($this->driverToken, Vehicle::sole()->id, [], ['promisedArrivalTime' => '18:00:00']);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$laterId}/publish")->assertOk();
    $later = ScheduledTrip::query()->where('commute_offer_id', $laterId)->where('trip_date', '2026-10-15')->sole();
    approveSeat($this->driverToken, requestSeat(verifiedPassenger('01112223366', device: 'pax-3'), $laterId, ['scheduledTripId' => $later->id])->assertStatus(201)->json('data.id'));

    $next = plan($this->driverToken, $this->trip->id)['next'];

    expect($next['tripId'])->toBe($later->id)
        ->and($next['fromLabel'])->toBeString()->not->toBe('');
});
