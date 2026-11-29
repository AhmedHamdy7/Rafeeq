<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Reliability\Models\ReliabilityEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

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

beforeEach(function () {
    Storage::fake('documents');

    $this->pair = msPair();
    $this->driverToken = $this->pair['driverToken'];
    $this->going = msTrip($this->pair['going'], 1);
    $this->date = $this->going->trip_date->toDateString();
    $this->return = msTripOnDate($this->pair['return'], $this->date);

    $this->paxToken = verifiedPassenger('01112223344');
    $this->goingBooking = msBook($this->driverToken, $this->paxToken, $this->pair['going'], (string) $this->going->id);
    $this->returnBooking = msBook($this->driverToken, $this->paxToken, $this->pair['return'], (string) $this->return->id);
    $this->price = (int) Booking::query()->findOrFail($this->goingBooking)->price_snapshot_piastres;
});

it('lists the upcoming days with both legs and their riders', function () {
    $days = $this->withToken($this->driverToken)->getJson("/api/v1/commutes/{$this->pair['going']}/upcoming-days")
        ->assertOk()->json('data.days');

    $day = collect($days)->firstWhere('date', $this->date);

    expect($day['legs'])->toHaveCount(2)
        ->and(collect($day['legs'])->pluck('leg')->all())->toBe(['going', 'return'])
        ->and(collect($day['legs'])->pluck('riders')->all())->toBe([1, 1])
        ->and($day['hoursAway'])->toBeInt();
});

it('previews a day by notice: free at 16 hours, 10% between 10 and 16, 25% under 10', function (int $hours, string $notice, int $percent) {
    msLeaveIn((string) $this->going->id, $hours * 60);

    $preview = $this->withToken($this->driverToken)
        ->getJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel-preview?legs=going")
        ->assertOk()->json('data');

    expect($preview['notice'])->toBe($notice)
        ->and($preview['feePercent'])->toBe($percent)
        ->and($preview['feePiastres'])->toBe(intdiv($this->price * $percent, 100))
        ->and($preview['legs'])->toHaveCount(1)
        ->and($preview['legs'][0]['leg'])->toBe('going')
        ->and($preview['legs'][0]['riders'][0])->toHaveKey('firstName')
        ->and($preview['hoursAway'])->toBeGreaterThanOrEqual($hours - 1);
})->with([[20, 'free', 0], [12, 'partial', 10], [5, 'late', 25]]);

it('cancels the chosen legs of a day in one call, tells the riders and charges the notice fee after the undo window', function () {
    msLeaveIn((string) $this->going->id, 5 * 60);

    $response = $this->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel", ['legs' => 'both'])
        ->assertOk();

    expect($response->json('data.legs'))->toHaveCount(2)
        ->and($response->json('meta.undo.token'))->toBeString()
        ->and(ScheduledTrip::query()->findOrFail($this->going->id)->status)->toBe(ScheduledTripStatus::Cancelled)
        ->and(ScheduledTrip::query()->findOrFail($this->return->id)->status)->toBe(ScheduledTripStatus::Cancelled)
        ->and(Booking::query()->findOrFail($this->goingBooking)->status)->toBe(BookingStatus::CancelledByDriver)
        ->and(msDriverFees())->toBe(0)
        ->and(Notification::query()->where('type', 'trip_day_cancelled')->count())->toBe(0);

    passUndoWindow();

    expect(msDriverFees())->toBe(intdiv($this->price * 25, 100))
        ->and(Notification::query()->where('type', 'trip_day_cancelled')->where('channel', 'in_app')->count())->toBe(2)
        ->and(ReliabilityEvent::query()->where('kind', 'driver_cancelled_day')->count())->toBeGreaterThan(0);
});

it('cancels only one leg when asked', function () {
    $this->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->pair['return']}/days/{$this->date}/cancel", ['legs' => 'return'])
        ->assertOk();

    expect(ScheduledTrip::query()->findOrFail($this->going->id)->status)->toBe(ScheduledTripStatus::Scheduled)
        ->and(ScheduledTrip::query()->findOrFail($this->return->id)->status)->toBe(ScheduledTripStatus::Cancelled);
});

it('undoes a cancelled day exactly, with nothing told and nothing charged', function () {
    msLeaveIn((string) $this->going->id, 5 * 60);
    $seats = ScheduledTrip::query()->findOrFail($this->going->id)->seats_taken;

    $token = $this->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel", ['legs' => 'both'])
        ->assertOk()->json('meta.undo.token');

    $this->withToken($this->driverToken)->postJson("/api/v1/undo/{$token}")->assertOk();
    passUndoWindow();

    expect(ScheduledTrip::query()->findOrFail($this->going->id)->status)->toBe(ScheduledTripStatus::Scheduled)
        ->and(ScheduledTrip::query()->findOrFail($this->going->id)->seats_taken)->toBe($seats)
        ->and(Booking::query()->findOrFail($this->goingBooking)->status)->toBe(BookingStatus::Confirmed)
        ->and(Booking::query()->findOrFail($this->returnBooking)->cancelled_at)->toBeNull()
        ->and(msDriverFees())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0)
        ->and(Notification::query()->where('type', 'trip_day_cancelled')->count())->toBe(0)
        ->and(OutboxEvent::query()->whereNull('published_at')->count())->toBe(0);
});

it('answers 410 when the undo window has passed', function () {
    $token = $this->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel", ['legs' => 'going'])
        ->assertOk()->json('meta.undo.token');

    $this->travel(11)->seconds();

    $this->withToken($this->driverToken)->postJson("/api/v1/undo/{$token}")->assertStatus(410)->assertJsonPath('error.code', 'UNDO_EXPIRED');
});

it('keeps another driver out and refuses an unknown leg', function () {
    $this->withToken(verifiedPassenger('01100000009', device: 'other'))
        ->getJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel-preview")
        ->assertNotFound();

    $this->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->pair['going']}/days/{$this->date}/cancel", ['legs' => 'sideways'])
        ->assertStatus(422);
});

it('removes the old per-trip cancel routes', function () {
    expect(registeredV1Paths())->not->toContain('POST /v1/trips/{trip}/cancel')
        ->and(registeredV1Paths())->not->toContain('GET /v1/trips/{trip}/cancel-preview')
        ->and(registeredV1Paths())->not->toContain('GET /v1/commutes/{commute}/cancel-preview');
});
