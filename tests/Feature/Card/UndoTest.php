<?php

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Events\OutboxEventPublished;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Undo\Models\UndoToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.testing.api' => true]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->requestId = requestSeat($this->riderToken, $this->commuteId, ['scheduledTripId' => $this->trip->id])->assertStatus(201)->json('data.id');
    $this->riderId = (string) User::query()->where('phone_e164', '+201112223344')->value('id');

    OutboxEvent::query()->delete();
    Notification::query()->delete();
});

function declineWithUndo(string $driverToken, string $requestId): array
{
    test()->flushHeaders();

    return test()->withToken($driverToken)
        ->postJson("/api/v1/driver/seat-requests/{$requestId}/reject", ['reasonCode' => 'car_full'])
        ->assertOk()
        ->json('meta.undo');
}

it('answers a decline with an undo token valid for the setting', function () {
    $undo = declineWithUndo($this->driverToken, $this->requestId);

    expect($undo['token'])->toBeString()
        ->and(now()->diffInSeconds($undo['until']))->toEqualWithDelta((float) config('rafeeq.ui.undo_seconds'), 1.0);
});

it('reverts the decline inside the window, and nothing is ever told', function () {
    Event::fake([OutboxEventPublished::class]);

    $undo = declineWithUndo($this->driverToken, $this->requestId);

    expect(SeatRequest::query()->findOrFail($this->requestId)->status)->toBe(SeatRequestStatus::Rejected)
        ->and(OutboxEvent::query()->whereNull('published_at')->count())->toBeGreaterThan(0)
        ->and(Notification::query()->where('user_id', $this->riderId)->count())->toBe(0);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")
        ->assertOk()
        ->assertJsonPath('data.action', 'seat_request.reject');

    test()->travel(1)->minutes();
    test()->artisan('outbox:publish')->assertExitCode(0);

    expect(SeatRequest::query()->findOrFail($this->requestId)->status)->toBe(SeatRequestStatus::Pending)
        ->and(Notification::query()->where('user_id', $this->riderId)->count())->toBe(0)
        ->and(OutboxEvent::query()->where('type', OutboxEventType::Notification->value)->count())->toBe(0)
        ->and(OutboxEvent::query()->where('type', OutboxEventType::CardUpdated->value)->count())->toBe(0);

    Event::assertNotDispatched(OutboxEventPublished::class);
});

it('sends the side effects once the window has passed', function () {
    declineWithUndo($this->driverToken, $this->requestId);

    test()->travel((int) config('rafeeq.ui.undo_seconds') + 1)->seconds();
    test()->artisan('outbox:publish')->assertExitCode(0);

    expect(Notification::query()->where('user_id', $this->riderId)->where('type', 'seat_declined')->count())->toBeGreaterThan(0)
        ->and(OutboxEvent::query()->whereNull('published_at')->count())->toBe(0);
});

it('answers 410 UNDO_EXPIRED after the window', function () {
    $undo = declineWithUndo($this->driverToken, $this->requestId);

    test()->travel((int) config('rafeeq.ui.undo_seconds') + 1)->seconds();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")
        ->assertStatus(410)
        ->assertJsonPath('error.code', 'UNDO_EXPIRED');

    expect(SeatRequest::query()->findOrFail($this->requestId)->status)->toBe(SeatRequestStatus::Rejected);
});

it('answers 410 once something depends on it', function () {
    $undo = declineWithUndo($this->driverToken, $this->requestId);

    SeatRequest::query()->whereKey($this->requestId)->update(['status' => SeatRequestStatus::Withdrawn->value]);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")
        ->assertStatus(410)
        ->assertJsonPath('error.code', 'UNDO_EXPIRED');
});

it('undoes only once, and only for the person who acted', function () {
    $undo = declineWithUndo($this->driverToken, $this->requestId);

    test()->flushHeaders()->withToken($this->riderToken)->postJson("/api/v1/undo/{$undo['token']}")->assertNotFound();
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertOk();
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertStatus(410);
});

it('lets staging end the window at once with a testing call', function () {
    $undo = declineWithUndo($this->driverToken, $this->requestId);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/undo/{$undo['token']}/expire")
        ->assertOk()
        ->assertJsonPath('data.expired', true);

    expect(Notification::query()->where('user_id', $this->riderId)->where('type', 'seat_declined')->count())->toBeGreaterThan(0);

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertStatus(410);
});

it('prunes tokens after an hour', function () {
    declineWithUndo($this->driverToken, $this->requestId);

    test()->travel(61)->minutes();
    test()->artisan('model:prune', ['--model' => [UndoToken::class]])->assertExitCode(0);

    expect(UndoToken::query()->count())->toBe(0);
});

it('locks its pending pushes before checking they are unsent, so a push going out at the edge of the window wins', function () {
    Event::fake([OutboxEventPublished::class]);
    $undo = declineWithUndo($this->driverToken, $this->requestId);

    $locked = false;
    DB::listen(function ($query) use (&$locked): void {
        if (str_contains($query->sql, 'from `outbox_events`') && str_contains($query->sql, 'for update')) {
            $locked = true;
        }
    });

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/undo/{$undo['token']}")->assertOk();

    expect($locked)->toBeTrue();
});
