<?php

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Events\OutboxEventPublished;
use App\Domains\Outbox\Models\OutboxEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
    $this->riderId = (string) User::query()->where('phone_e164', '+201112223344')->value('id');
});

function homeCall(string $token, string $path, ?string $etag = null)
{
    test()->flushHeaders();

    return test()->withToken($token)->withHeaders($etag === null ? [] : ['If-None-Match' => $etag])->getJson($path);
}

dataset('aggregates', [
    'passenger home' => ['/api/v1/home', 'riderToken'],
    'driver home' => ['/api/v1/driver/home', 'driverToken'],
]);

it('answers 304 on a second call with If-None-Match, running no aggregate query', function (string $path, string $who) {
    $first = homeCall($this->{$who}, $path)->assertOk();
    $etag = $first->headers->get('ETag');

    expect($etag)->not->toBeNull();

    DB::flushQueryLog();
    DB::enableQueryLog();

    homeCall($this->{$who}, $path, $etag)->assertStatus(304)->assertHeader('ETag', $etag);

    $tables = collect(DB::getQueryLog())->map(fn (array $query): string => $query['query']);
    DB::disableQueryLog();

    expect($tables->reject(fn (string $sql): bool => (bool) preg_match('/personal_access_tokens|from `users`|update `users`|user_state_versions|`devices`|update `personal_access_tokens`/', $sql))->values()->all())
        ->toBe([]);
})->with('aggregates');

it('changes the ETag when a card changes', function (string $path, string $who) {
    $etag = homeCall($this->{$who}, $path)->assertOk()->headers->get('ETag');

    DB::transaction(fn () => CardChanges::of($this->riderId, CardKind::SeatRequest, $this->requestId)
        ->add((string) User::query()->where('phone_e164', '+201012345678')->value('id'), CardKind::SeatRequest, $this->requestId)
        ->flush());

    $next = homeCall($this->{$who}, $path, $etag)->assertOk()->headers->get('ETag');

    expect($next)->not->toBe($etag);
})->with('aggregates');

it('changes the ETag when the driver answers a request', function () {
    $etag = homeCall($this->riderToken, '/api/v1/home')->assertOk()->headers->get('ETag');

    test()->flushHeaders()->withToken($this->driverToken)
        ->postJson("/api/v1/driver/seat-requests/{$this->requestId}/reject", ['reasonCode' => 'car_full'])->assertOk();

    expect(homeCall($this->riderToken, '/api/v1/home', $etag)->assertOk()->headers->get('ETag'))->not->toBe($etag);
});

it('changes the ETag when a sweep changes a card', function () {
    $etag = homeCall($this->riderToken, '/api/v1/home')->assertOk()->headers->get('ETag');

    DB::table('seat_requests')->where('id', $this->requestId)->update(['expires_at' => now()->subMinute()]);
    test()->artisan('requests:expire')->assertExitCode(0);

    expect(homeCall($this->riderToken, '/api/v1/home', $etag)->assertOk()->headers->get('ETag'))->not->toBe($etag);
});

it('changes the ETag by itself once midnight passes', function (string $path, string $phone) {
    $user = User::query()->where('phone_e164', $phone)->sole();
    test()->actingAs($user, 'sanctum');

    $etag = test()->getJson($path)->assertOk()->headers->get('ETag');

    test()->withHeaders(['If-None-Match' => $etag])->getJson($path)->assertStatus(304);

    test()->travelTo(CarbonImmutable::now('Africa/Cairo')->addDay()->startOfDay()->addMinute());

    expect(test()->withHeaders(['If-None-Match' => $etag])->getJson($path)->assertOk()->headers->get('ETag'))->not->toBe($etag);
})->with([
    'passenger home' => ['/api/v1/home', '+201112223344'],
    'driver home' => ['/api/v1/driver/home', '+201012345678'],
]);

it('changes the ETag once the next boundary passes', function () {
    $etag = homeCall($this->riderToken, '/api/v1/home')->assertOk()->headers->get('ETag');

    test()->travel((int) config('rafeeq.home.etag_max_age_seconds') + 1)->seconds();

    expect(homeCall($this->riderToken, '/api/v1/home', $etag)->assertOk()->headers->get('ETag'))->not->toBe($etag);
});

it('bumps thirty riders in one transaction with one UPDATE', function () {
    $riders = User::factory()->count(30)->create()->modelKeys();
    $before = UserState::versions($riders);

    DB::flushQueryLog();
    DB::enableQueryLog();

    DB::transaction(function () use ($riders): void {
        $changes = new CardChanges;

        foreach ($riders as $id) {
            $changes->add($id, CardKind::Booking, "b-{$id}");
        }

        $changes->flush();
    });

    $updates = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_starts_with(strtolower($q['query']), 'update `user_state_versions`'));
    DB::disableQueryLog();

    expect($updates)->toHaveCount(1)
        ->and($updates->first()['query'])->toContain('order by `user_id` asc');

    foreach (UserState::versions($riders) as $id => $version) {
        expect($version)->toBe($before[$id] + 1);
    }
});

it('creates a version row for every new member', function () {
    $user = User::factory()->create();

    expect(UserState::version($user->id))->toBe(1);
});

it('broadcasts nothing for a card change that rolls back', function () {
    Event::fake([OutboxEventPublished::class]);
    $before = OutboxEvent::query()->where('type', OutboxEventType::CardUpdated->value)->count();

    try {
        DB::transaction(function (): void {
            CardChanges::of($this->riderId, CardKind::SeatRequest, $this->requestId)->flush();

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(OutboxEvent::query()->where('type', OutboxEventType::CardUpdated->value)->count())->toBe($before);
    Event::assertNotDispatched(OutboxEventPublished::class);
});

it('broadcasts a committed card change once, as card.updated on her own channel', function () {
    Event::fake([OutboxEventPublished::class]);
    OutboxEvent::query()->delete();

    DB::transaction(fn () => CardChanges::of($this->riderId, CardKind::SeatRequest, $this->requestId)->flush());

    test()->artisan('outbox:publish')->assertExitCode(0);

    $event = OutboxEvent::query()->where('type', OutboxEventType::CardUpdated->value)->sole();

    expect($event->channel)->toBe("user.{$this->riderId}")
        ->and($event->payload)->toEqual(['kind' => 'seat_request', 'id' => $this->requestId])
        ->and($event->dedupe_key)->toBe("card:{$this->riderId}:seat_request:{$this->requestId}:".UserState::version($this->riderId))
        ->and($event->published_at)->not->toBeNull();

    Event::assertDispatchedTimes(OutboxEventPublished::class, 1);
});
