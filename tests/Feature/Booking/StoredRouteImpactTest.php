<?php

use App\Domains\Booking\Jobs\RefreshRouteImpacts;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\ScheduleLock;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\QueryBudget;

beforeEach(function () {
    $this->driverToken = approvedDriver();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id, ['seatsTotal' => 3]);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->paxToken = verifiedPassenger('01112223344');
});

function homeRequestRow(string $driverToken): ?array
{
    return test()->flushHeaders()->withToken($driverToken)->getJson('/api/v1/driver/home')
        ->assertOk()->json('data.pendingRequests.items.0');
}

function listedRequestRow(string $driverToken): array
{
    return test()->flushHeaders()->withToken($driverToken)->getJson('/api/v1/driver/seat-requests?status=PENDING')
        ->assertOk()->json('data.0');
}

function askFor(string $token, string $commuteId, string $tripId, array $extra = []): string
{
    return requestSeat($token, $commuteId, ['scheduledTripId' => $tripId, ...$extra])->assertStatus(201)->json('data.id');
}

it('stores the impact when she asks and shows it on driver home', function () {
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $stored = SeatRequest::query()->findOrFail($id);

    expect($stored->route_impact['tripId'])->toBe($this->trip->id)
        ->and($stored->route_impact_due_at->isFuture())->toBeTrue()
        ->and(homeRequestRow($this->driverToken)['impact'])->toBe(listedRequestRow($this->driverToken)['impact']);
});

it('reads driver home without measuring any route', function () {
    askFor($this->paxToken, $this->commuteId, $this->trip->id);
    test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk();
    Cache::flush();

    $queries = QueryBudget::capture(fn () => homeRequestRow($this->driverToken));

    expect(array_values(array_filter($queries, fn (array $query): bool => str_contains($query['sql'], 'route_cache'))))->toBe([]);
});

it('measures on the spot when nothing is saved yet', function () {
    Queue::fake([RefreshRouteImpacts::class]);
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    askFor(verifiedPassenger('01223339999', device: 'pax-2'), $this->commuteId, $this->trip->id, ['pickupLat' => 30.0622, 'pickupLng' => 31.4000]);
    SeatRequest::query()->toBase()->update(['route_impact' => null, 'route_impact_due_at' => null]);

    $rows = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')
        ->assertOk()->json('data.pendingRequests.items');
    $listed = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/seat-requests?status=PENDING')
        ->assertOk()->json('data');

    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->pluck('impact.tripId')->all())->toBe([$this->trip->id, $this->trip->id])
        ->and(collect($rows)->keyBy('id')->toArray())->toEqual(collect($listed)->keyBy('id')->toArray())
        ->and($rows[0]['fit'])->not->toHaveKey('calculating')
        ->and(SeatRequest::query()->findOrFail($id)->route_impact)->toBeNull();

    Queue::assertPushed(RefreshRouteImpacts::class, fn (RefreshRouteImpacts $job): bool => $job->commuteOfferId === $this->commuteId);
});

it('measures on the spot rather than showing an overdue figure', function () {
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $measured = homeRequestRow($this->driverToken);
    SeatRequest::query()->whereKey($id)->toBase()->update([
        'route_impact' => json_encode([...$measured['impact'], 'addedMinutes' => 99]),
        'route_impact_due_at' => now()->subMinute(),
    ]);
    Cache::flush();

    expect(homeRequestRow($this->driverToken))->toBe($measured);
});

it('shows the new figure as soon as the day changes, even with nothing working the queue', function () {
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $other = askFor(verifiedPassenger('01223339999', device: 'pax-2'), $this->commuteId, $this->trip->id, ['pickupLat' => 30.0622, 'pickupLng' => 31.4000]);
    homeRequestRow($this->driverToken);

    Queue::fake([RefreshRouteImpacts::class]);
    approveSeat($this->driverToken, $other);

    expect(SeatRequest::query()->findOrFail($id)->route_impact_due_at)->toBeNull()
        ->and(homeRequestRow($this->driverToken)['impact'])->toBe(listedRequestRow($this->driverToken)['impact']);
});

it('sends no arrival figures for a route that cannot be measured', function () {
    askFor($this->paxToken, $this->commuteId, $this->trip->id, ['pickupLat' => 30.0622, 'pickupLng' => 31.4000]);
    CommuteLocation::query()->where('commute_offer_id', $this->commuteId)->where('type', 'destination')->firstOrFail()->delete();

    foreach ([homeRequestRow($this->driverToken), listedRequestRow($this->driverToken)] as $row) {
        expect($row['impact'])->toBeNull()
            ->and($row['fit'])->toMatchArray(['level' => 'costs', 'addedMinutes' => null, 'arrivesOnTime' => null, 'lateMinutes' => null, 'projectedArrivalLocal' => null]);
    }
});

it('still answers driver home when the routing provider fails', function () {
    Queue::fake([RefreshRouteImpacts::class]);
    askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $this->mock(GeoQueryEngine::class)->shouldReceive('routeBetween')->andThrow(new RuntimeException('provider down'));
    SeatRequest::query()->toBase()->update(['route_impact' => null, 'route_impact_due_at' => null]);

    expect(homeRequestRow($this->driverToken))->toMatchArray(['impact' => null])
        ->and(homeRequestRow($this->driverToken)['fit']['arrivesOnTime'])->toBeNull();
});

it('measures again when another rider joins the day', function () {
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $before = SeatRequest::query()->findOrFail($id);
    $other = askFor(verifiedPassenger('01223339999', device: 'pax-2'), $this->commuteId, $this->trip->id, ['pickupLat' => 30.0622, 'pickupLng' => 31.4000]);

    approveSeat($this->driverToken, $other);

    $after = SeatRequest::query()->findOrFail($id);

    expect($after->route_impact_revision)->toBeGreaterThan($before->route_impact_revision)
        ->and(homeRequestRow($this->driverToken)['impact'])->toBe(listedRequestRow($this->driverToken)['impact']);
});

it('measures again when the day is retimed', function () {
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);

    $this->trip->forceFill([
        'departure_at' => now()->addHours(2),
        'promised_arrival_at' => now()->addHours(2)->addMinute(),
    ])->save();

    expect(SeatRequest::query()->findOrFail($id)->route_impact['blockReason'])->toBe('promised_arrival')
        ->and(homeRequestRow($this->driverToken)['impact']['canAccept'])->toBeFalse();
});

it('measures again from the sweep once the day locks', function () {
    $this->trip->forceFill(['departure_at' => now()->addHours(30), 'promised_arrival_at' => now()->addHours(30)->addMinute()])->save();
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $stored = fn (): SeatRequest => SeatRequest::query()->findOrFail($id);

    expect($stored()->route_impact['canAccept'])->toBeTrue()
        ->and($stored()->route_impact_due_at->toIso8601String())->toBe(ScheduleLock::lockedFrom($this->trip)->toIso8601String());

    test()->travelTo($stored()->route_impact_due_at->copy()->addMinute());
    $this->artisan('requests:refresh-route-impacts')->assertSuccessful();

    expect($stored()->route_impact['canAccept'])->toBeFalse()
        ->and($stored()->route_impact_due_at->isFuture())->toBeTrue();
});

it('keeps the measurement through an undone decline unless the day changed meanwhile', function (bool $retimed, int $measurements) {
    config(['rafeeq.testing.api' => true]);
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    $revision = fn (): int => SeatRequest::query()->findOrFail($id)->route_impact_revision;

    $undo = test()->flushHeaders()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/seat-requests/{$id}/reject", ['reasonCode' => 'car_full'])
        ->assertOk()->json('meta.undo.token');
    $before = $revision();

    if ($retimed) {
        $this->trip->forceFill(['departure_at' => $this->trip->departure_at->copy()->addMinutes(5)])->save();
    }

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo}")->assertOk();

    expect($revision() - $before)->toBe($measurements)
        ->and(homeRequestRow($this->driverToken)['impact'])->not->toBeNull();
})->with([
    'nothing changed' => [false, 0],
    'the day was retimed' => [true, 3],
]);

it('leaves a decided request alone', function () {
    $id = askFor($this->paxToken, $this->commuteId, $this->trip->id);
    approveSeat($this->driverToken, $id);
    SeatRequest::query()->whereKey($id)->toBase()->update(['route_impact_due_at' => now()->subHour()]);
    $revision = SeatRequest::query()->findOrFail($id)->route_impact_revision;

    $this->artisan('requests:refresh-route-impacts')->assertSuccessful();

    expect(SeatRequest::query()->findOrFail($id)->route_impact_revision)->toBe($revision);
});
