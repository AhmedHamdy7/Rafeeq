<?php

use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Support\SettlementWeek;
use App\Domains\Trip\Models\TripSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->vehicleId = Vehicle::sole()->id;
    $this->commuteIds = [];

    foreach (['07:00:00', '10:00:00', '14:00:00', '18:00:00'] as $arrival) {
        $id = readyCommute($this->driverToken, $this->vehicleId, [], ['promisedArrivalTime' => $arrival]);
        test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$id}/publish")->assertOk();
        $this->commuteIds[] = $id;
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-06 04:00:00', 'Africa/Cairo'));
});

function drivesTab(string $token, array $headers = []): array
{
    return test()->flushHeaders()->withToken($token)->withHeaders($headers)->getJson('/api/v1/driver/drives')->assertOk()->json('data');
}

it('answers the Drives tab in one call, at most three rows a section with totals', function () {
    $data = drivesTab($this->driverToken);

    expect(array_keys($data))->toBe(['requests', 'today', 'draft', 'trips', 'week', 'fee', 'ridersNeedTrip'])
        ->and($data['requests'])->toBeNull()
        ->and($data['draft'])->toBeNull()
        ->and($data['today']['date'])->toBe('2026-12-06')
        ->and($data['today']['total'])->toBe(4)
        ->and($data['today']['items'])->toHaveCount(3)
        ->and(array_keys($data['today']['items'][0]))->toBe(['tripId', 'commuteId', 'date', 'leg', 'leaveAtLocal', 'destinationLabel', 'riders', 'riderNames', 'finishedAtLocal', 'seatsTaken', 'seatsTotal', 'card'])
        ->and($data['today']['items'][0]['card']['reason'])->toBe('drive_today')
        ->and($data['trips']['total'])->toBe(4)
        ->and($data['trips']['items'])->toHaveCount(3)
        ->and(array_keys($data['trips']['items'][0]))->toBe(['commuteId', 'label', 'daysLabel', 'legs', 'seats', 'arriveByLocal', 'leaveAtLocal', 'status', 'pausedFrom'])
        ->and($data['trips']['items'][0])->toMatchArray(['legs' => ['going'], 'seats' => 3, 'status' => 'open', 'pausedFrom' => null, 'daysLabel' => 'Sun–Thu'])
        ->and($data['week'])->toMatchArray(['from' => '2026-12-05', 'to' => '2026-12-11', 'total' => 20, 'noDrives' => ['2026-12-05', '2026-12-11']])
        ->and(array_column($data['week']['days'], 'date'))->toBe(['2026-12-06', '2026-12-07', '2026-12-08'])
        ->and($data['week']['days'][0]['drives'])->toHaveCount(4)
        ->and($data['fee'])->toBe(['soFarPiastres' => 0, 'projectedPiastres' => 0, 'dueAt' => SettlementWeek::dueAt('2026-12-05')->utc()->toIso8601String(), 'weekSoFarPiastres' => 0, 'weekFrom' => '2026-12-05', 'weekTo' => '2026-12-11', 'overdue' => null])
        ->and($data['ridersNeedTrip'])->toBe(['items' => [], 'total' => 0]);
});

it('shows Requests only while someone waits for an answer, best fit first', function () {
    $tripId = drivesTab($this->driverToken)['today']['items'][1]['tripId'];
    $token = verifiedPassenger('01112223344', device: 'pax-1');
    $requestId = requestSeat($token, $this->commuteIds[1], ['scheduledTripId' => $tripId])->assertStatus(201)->json('data.id');

    $requests = drivesTab($this->driverToken)['requests'];

    expect($requests['needsYou'])->toBe(1)
        ->and($requests['waitingList'])->toBe(0)
        ->and($requests['rows'])->toHaveCount(1)
        ->and($requests['rows'][0])->toMatchArray([
            'seatRequestId' => $requestId,
            'kind' => 'one_ride',
            'leg' => 'going',
            'daysLabel' => 'Sun 6 Dec',
        ])
        ->and($requests['rows'][0]['firstName'])->not->toBeNull()
        ->and($requests['rows'][0]['fit'])->toBeIn(['fits', 'costs']);
});

it('labels a trip pausing before its date and paused after, and shows an unfinished draft', function () {
    CommuteOffer::query()->whereKey($this->commuteIds[0])->update(['intake' => CommuteIntake::PausedForPause->value, 'paused_from' => '2026-12-10']);
    CommuteOffer::query()->whereKey($this->commuteIds[1])->update(['operation' => CommuteOperation::Paused->value, 'paused_from' => '2026-12-06']);
    $draftId = createCommute($this->driverToken, $this->vehicleId)->assertStatus(201)->json('data.id');

    $data = drivesTab($this->driverToken);
    $byId = collect($data['trips']['items'])->keyBy('commuteId');

    expect($byId[$this->commuteIds[0]])->toMatchArray(['status' => 'pausing', 'pausedFrom' => '2026-12-10'])
        ->and($byId[$this->commuteIds[1]])->toMatchArray(['status' => 'paused', 'pausedFrom' => '2026-12-06'])
        ->and($data['draft'])->toMatchArray(['commuteId' => $draftId, 'stepsDone' => 1, 'stepsTotal' => 3])
        ->and($data['draft']['legs'][0])->toMatchArray(['leg' => 'going', 'state' => 'not_published']);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 04:00:00', 'Africa/Cairo'));

    expect(collect(drivesTab($this->driverToken)['trips']['items'])->keyBy('commuteId')[$this->commuteIds[0]]['status'])->toBe('open');
});

it('labels a trip still waiting for the driver to be verified as waiting, not open', function () {
    CommuteOffer::query()->whereKey($this->commuteIds[0])->update(['status' => CommuteOfferStatus::AwaitingVerification->value]);

    $byId = collect(drivesTab($this->driverToken)['trips']['items'])->keyBy('commuteId');

    expect($byId[$this->commuteIds[0]]['status'])->toBe('waiting')
        ->and($byId[$this->commuteIds[1]]['status'])->toBe('open');
});

it('answers 304 to a repeat and a new body after a change', function () {
    $first = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/drives')->assertOk();
    $etag = $first->headers->get('ETag');

    test()->flushHeaders()->withToken($this->driverToken)->withHeaders(['If-None-Match' => $etag])->getJson('/api/v1/driver/drives')->assertStatus(304);

    requestSeat(verifiedPassenger('01112223344', device: 'pax-1'), $this->commuteIds[0], [
        'scheduledTripId' => $first->json('data.today.items.0.tripId'),
    ])->assertStatus(201);

    $after = test()->flushHeaders()->withToken($this->driverToken)->withHeaders(['If-None-Match' => $etag])->getJson('/api/v1/driver/drives')->assertOk();

    expect($after->headers->get('ETag'))->not->toBe($etag)
        ->and($after->json('data.requests.needsYou'))->toBe(1);
});

it('gives the full lists for today and any week', function () {
    $today = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/drives/today')->assertOk()->json('data');

    expect($today['items'])->toHaveCount(4)->and($today['total'])->toBe(4);

    $week = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/drives/week?from=2026-12-16')->assertOk()->json('data');

    expect($week['from'])->toBe('2026-12-12')
        ->and($week['to'])->toBe('2026-12-18')
        ->and($week['days'])->toHaveCount(5)
        ->and($week['total'])->toBe(20)
        ->and($week['noDrives'])->toBe(['2026-12-12', '2026-12-18']);

    test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/drives/week?from=next-week')->assertStatus(422);
});

it('names the riders of each drive, and when a finished drive ended', function () {
    $tripId = drivesTab($this->driverToken)['today']['items'][0]['tripId'];
    $token = verifiedPassenger('01112223344', device: 'pax-1');
    approveSeat($this->driverToken, requestSeat($token, $this->commuteIds[0], ['scheduledTripId' => $tripId])->assertStatus(201)->json('data.id'));
    $name = User::query()->where('phone_e164', '+201112223344')->value('public_first_name');
    TripSession::query()->create(['scheduled_trip_id' => $tripId, 'started_at' => now()])->forceFill(['completed_at' => CarbonImmutable::parse('2026-12-06 07:54:00', 'Africa/Cairo')->utc()])->save();

    $item = collect(drivesTab($this->driverToken)['today']['items'])->firstWhere('tripId', $tripId);

    expect($item['riderNames'])->toBe([$name])
        ->and($item['commuteId'])->toBe($this->commuteIds[0])
        ->and($item['finishedAtLocal'])->toBe('2026-12-06 07:54:00');
});

it('gives each request row its added minutes and her pickup', function () {
    $tripId = drivesTab($this->driverToken)['today']['items'][1]['tripId'];
    requestSeat(verifiedPassenger('01112223344', device: 'pax-1'), $this->commuteIds[1], ['scheduledTripId' => $tripId])->assertStatus(201);

    $row = drivesTab($this->driverToken)['requests']['rows'][0];

    expect($row)->toHaveKeys(['addedMinutes', 'pickupLabel'])
        ->and($row['pickupLabel'])->not->toBeNull()
        ->and($row['fit'] === 'fits' ? $row['addedMinutes'] === 0 : $row['addedMinutes'] === null || is_int($row['addedMinutes']))->toBeTrue();
});

it('gives each trip its arrive-by and leave time', function () {
    $byId = collect(drivesTab($this->driverToken)['trips']['items'])->keyBy('commuteId');

    expect($byId[$this->commuteIds[0]]['arriveByLocal'])->toBe('07:00')
        ->and($byId[$this->commuteIds[1]]['arriveByLocal'])->toBe('10:00')
        ->and($byId[$this->commuteIds[0]]['leaveAtLocal'])->not->toBeNull();
});
