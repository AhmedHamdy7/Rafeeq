<?php

use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Outbox\Actions\PublishOutboxEventAction;
use App\Domains\Outbox\Contracts\AppliesEffect;
use App\Domains\Outbox\Effects\RecordReliabilityEventEffect;
use App\Domains\Outbox\Enums\OutboxEffect;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Events\OutboxEventPublished;
use App\Domains\Outbox\Jobs\PublishOutboxEvent;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Outbox\Support\Effects;
use App\Domains\Outbox\Support\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

it('records one outbox row per dedupe key however often the producer runs', function () {
    $user = User::factory()->create();

    foreach (range(1, 3) as $ignored) {
        Notifier::send($user, NotificationType::SeatDeclined, ['name' => 'Nour'], ['seatRequestId' => 'r1'], dedupeKey: 'seat_declined:r1');
    }

    expect(OutboxEvent::query()->where('dedupe_key', 'seat_declined:r1')->count())->toBe(1)
        ->and(Notification::query()->where('user_id', $user->id)->where('channel', 'in_app')->count())->toBe(1);
});

it('dispatches the live publisher on the high-priority queue', function () {
    Queue::fake();

    Outbox::record(OutboxEventType::CardUpdated, Outbox::userChannel('u1'), ['kind' => 'booking', 'id' => 'b1'], 'booking:b1:1');

    Queue::assertPushedOn('high', PublishOutboxEvent::class);
});

it('publishes only after the transaction commits', function () {
    Event::fake([OutboxEventPublished::class]);

    DB::transaction(function (): void {
        Outbox::record(OutboxEventType::CardUpdated, Outbox::userChannel('u1'), ['kind' => 'booking', 'id' => 'b1'], 'booking:b1:4');

        Event::assertNotDispatched(OutboxEventPublished::class);
        expect(OutboxEvent::query()->where('dedupe_key', 'booking:b1:4')->sole()->published_at)->toBeNull();
    });

    Event::assertDispatchedTimes(OutboxEventPublished::class, 1);
});

it('publishes a committed event within two seconds of the commit', function () {
    Event::fake([OutboxEventPublished::class]);

    $committedAt = CarbonImmutable::now();

    DB::transaction(fn () => Outbox::record(OutboxEventType::CardUpdated, Outbox::userChannel('u1'), ['kind' => 'booking', 'id' => 'b1'], 'booking:b1:2'));

    $event = OutboxEvent::query()->where('dedupe_key', 'booking:b1:2')->sole();

    expect($event->published_at)->not->toBeNull()
        ->and($committedAt->diffInSeconds($event->published_at))->toBeLessThan(2);

    Event::assertDispatchedTimes(OutboxEventPublished::class, 1);
});

it('records and announces nothing for a rolled-back change', function () {
    Event::fake([OutboxEventPublished::class]);

    try {
        DB::transaction(function (): void {
            Outbox::record(OutboxEventType::CardUpdated, Outbox::userChannel('u1'), ['kind' => 'booking', 'id' => 'b1'], 'booking:b1:3');

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(OutboxEvent::query()->count())->toBe(0);
    Event::assertNotDispatched(OutboxEventPublished::class);
});

it('lets the thirty-second sweep catch a row whose live publish never ran', function () {
    Event::fake([OutboxEventPublished::class]);

    $missed = OutboxEvent::factory()->create();

    test()->artisan('outbox:publish')->assertExitCode(0);

    expect($missed->fresh()->published_at)->not->toBeNull();

    $sweep = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'outbox:publish'));

    expect($sweep->expression)->toBe('* * * * *')
        ->and($sweep->repeatSeconds)->toBe(30);
});

it('sends nothing twice when a publish is replayed', function () {
    Event::fake([OutboxEventPublished::class]);
    $user = User::factory()->create();

    Notifier::send($user, NotificationType::SeatDeclined, ['name' => 'Nour'], ['seatRequestId' => 'r9'], dedupeKey: 'seat_declined:r9');
    $row = OutboxEvent::query()->where('dedupe_key', 'seat_declined:r9')->sole();

    foreach (range(1, 3) as $ignored) {
        expect(app(PublishOutboxEventAction::class)->execute($row->id))->toBeFalse();
        (new PublishOutboxEvent($row->id))->handle(app(PublishOutboxEventAction::class));
    }

    test()->artisan('outbox:publish')->assertExitCode(0);

    expect(Notification::query()->where('user_id', $user->id)->where('channel', 'in_app')->count())->toBe(1)
        ->and($row->fresh()->attempts)->toBe(1);
});

it('holds back a row whose available_at is in the future, then sends it once due', function () {
    $user = User::factory()->create();
    $until = CarbonImmutable::now()->addSeconds(10);

    $row = Outbox::record(
        OutboxEventType::Notification,
        Outbox::userChannel($user->id),
        ['userId' => $user->id, 'notificationType' => NotificationType::SeatDeclined->value, 'params' => ['name' => 'Nour'], 'data' => [], 'quiet' => false, 'wording' => null],
        'held:1',
        availableAt: $until,
    );

    test()->artisan('outbox:publish')->assertExitCode(0);
    expect(app(PublishOutboxEventAction::class)->execute($row->id))->toBeFalse()
        ->and($row->fresh()->published_at)->toBeNull()
        ->and(Notification::query()->where('user_id', $user->id)->count())->toBe(0);

    test()->travelTo($until->addSecond());

    test()->artisan('outbox:publish')->assertExitCode(0);

    expect($row->fresh()->published_at)->not->toBeNull()
        ->and(Notification::query()->where('user_id', $user->id)->where('channel', 'in_app')->count())->toBe(1);
});

it('never broadcasts a notification row over the socket', function () {
    Event::fake([OutboxEventPublished::class]);

    Notifier::send(User::factory()->create(), NotificationType::SeatDeclined, ['name' => 'Nour'], ['seatRequestId' => 'r2']);

    Event::assertNotDispatched(OutboxEventPublished::class);
    expect(OutboxEventType::Notification->broadcasts())->toBeFalse()
        ->and(OutboxEventType::CardUpdated->broadcasts())->toBeTrue();
});

it('applies an effect when its row is published and never when the row is deleted first', function () {
    $applied = new ArrayObject;

    app()->bind(RecordReliabilityEventEffect::class, fn () => new class($applied) implements AppliesEffect
    {
        public function __construct(private ArrayObject $applied) {}

        public function apply(array $payload): void
        {
            $this->applied[] = $payload['userId'];
        }
    });

    $later = CarbonImmutable::now()->addMinute();

    Effects::record(OutboxEffect::ReliabilityEvent, ['userId' => 'kept'], 'kept', $later);
    Effects::record(OutboxEffect::ReliabilityEvent, ['userId' => 'undone'], 'undone', $later);
    Effects::record(OutboxEffect::ReliabilityEvent, ['userId' => 'kept'], 'kept', $later);

    expect($applied->getArrayCopy())->toBe([]);

    OutboxEvent::query()->where('dedupe_key', 'effect:reliability_event:undone')->delete();
    passUndoWindow();

    expect($applied->getArrayCopy())->toBe(['kept'])
        ->and(OutboxEventType::Effect->broadcasts())->toBeFalse();
});
