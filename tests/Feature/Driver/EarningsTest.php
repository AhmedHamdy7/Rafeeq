<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\DriverEarningsDay;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Actions\SettleBookingAction;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);
    test()->travelTo(CarbonImmutable::parse('2026-10-14 10:00', 'Africa/Cairo'));

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();

    $this->trips = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->limit(3)->get();

    $this->ride = function (string $phone, int $trip): Booking {
        $token = verifiedPassenger($phone, device: 'pax-'.$phone);

        return Booking::query()->findOrFail(approveSeat($this->driverToken, requestSeat($token, $this->commuteId, [
            'scheduledTripId' => $this->trips[$trip]->id,
        ])->assertStatus(201)->json('data.id')));
    };
});

function earnings(string $token, array $query = []): array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/earnings?'.http_build_query($query))->assertOk()->json('data');
}

function keysOf(array $payload): array
{
    $keys = [];

    array_walk_recursive($payload, function ($value, $key) use (&$keys): void {
        $keys[] = (string) $key;
    });

    foreach ($payload as $key => $value) {
        $keys[] = (string) $key;

        if (is_array($value)) {
            $keys = [...$keys, ...keysOf($value)];
        }
    }

    return array_values(array_unique($keys));
}

it('builds the daily rollup from the ledger by effective date and answers the month from it, with no fee anywhere', function () {
    $a = ($this->ride)('01112220001', 0);
    $b = ($this->ride)('01112220002', 0);
    $c = ($this->ride)('01112220003', 1);

    app(SettleBookingAction::class)->execute($a);
    app(SettleBookingAction::class)->execute($b);

    $day = DriverEarningsDay::query()->where('driver_id', $this->driver->id)->sole();
    $share = (int) $a->driver_amount_snapshot_piastres + (int) $b->driver_amount_snapshot_piastres;

    expect($day->date->toDateString())->toBe('2026-10-14')
        ->and($day->kept_piastres)->toBe($share)
        ->and($day->rides)->toBe(2);

    $unpaid = UnpaidRide::factory()->create([
        'booking_id' => $b->id,
        'passenger_user_id' => $b->passenger_user_id,
        'driver_user_id' => $this->driver->id,
        'amount_piastres' => (int) $b->price_snapshot_piastres,
        'status' => UnpaidRideStatus::Open,
    ]);

    expect($day->refresh()->kept_piastres)->toBe($share - (int) $b->price_snapshot_piastres);

    test()->travelTo(CarbonImmutable::parse('2026-10-17 12:00', 'Africa/Cairo'));
    app(SettleBookingAction::class)->execute($c);
    $unpaid->forceFill(['status' => UnpaidRideStatus::Collected->value, 'settled_at' => now()])->save();

    $later = DriverEarningsDay::query()->where('driver_id', $this->driver->id)->whereDate('date', '2026-10-17')->sole();

    expect($later->kept_piastres)->toBe((int) $c->driver_amount_snapshot_piastres + (int) $b->price_snapshot_piastres)
        ->and($later->rides)->toBe(1);

    $month = earnings($this->driverToken, ['month' => '2026-10']);
    $total = $share - (int) $b->price_snapshot_piastres + $later->kept_piastres;

    expect($month['month'])->toBe('2026-10')
        ->and($month['keptPiastres'])->toBe($total)
        ->and($month['rides'])->toBe(3)
        ->and(array_sum(array_column($month['weeks'], 'keptPiastres')))->toBe($total)
        ->and($month['weeks'][0])->toMatchArray(['from' => '2026-10-01', 'to' => '2026-10-02', 'keptPiastres' => 0, 'soFar' => false])
        ->and(collect($month['weeks'])->firstWhere('soFar', true))->toMatchArray(['from' => '2026-10-17', 'to' => '2026-10-23', 'keptPiastres' => $later->kept_piastres])
        ->and(collect($month['weeks'])->last()['from'])->toBe('2026-10-17')
        ->and($month['pastDrives']['items'])->toHaveCount(2)
        ->and($month['pastDrives']['items'][0])->toMatchArray(['tripId' => $this->trips[1]->id, 'leg' => 'going', 'riders' => 1, 'keptPiastres' => (int) $c->driver_amount_snapshot_piastres])
        ->and($month['pastDrives']['items'][1])->toMatchArray(['tripId' => $this->trips[0]->id, 'riders' => 2, 'keptPiastres' => $share - (int) $b->price_snapshot_piastres]);

    $keys = keysOf($month);

    expect(collect($keys)->filter(fn (string $key): bool => str_contains(strtolower($key), 'fee') || str_contains(strtolower($key), 'commission'))->all())->toBe([]);
});

it('pages past drives with a cursor', function () {
    foreach ([0, 1, 2] as $trip) {
        app(SettleBookingAction::class)->execute(($this->ride)('0111222000'.$trip, $trip));
    }

    $first = earnings($this->driverToken, ['perPage' => 2]);
    $second = earnings($this->driverToken, ['perPage' => 2, 'cursor' => $first['pastDrives']['nextCursor']]);

    expect($first['pastDrives']['items'])->toHaveCount(2)
        ->and($first['pastDrives']['nextCursor'])->toBeString()
        ->and($second['pastDrives']['items'])->toHaveCount(1)
        ->and($second['pastDrives']['items'][0]['tripId'])->toBe($this->trips[0]->id)
        ->and($second['pastDrives']['nextCursor'])->toBeNull();
});

it('rebuilds every driver day from the ledger on demand', function () {
    app(SettleBookingAction::class)->execute(($this->ride)('01112220001', 0));
    $kept = DriverEarningsDay::query()->sole()->kept_piastres;

    DriverEarningsDay::query()->delete();

    $this->artisan('earnings:rebuild-day', ['--since' => '2026-10-01'])->assertSuccessful();

    expect(DriverEarningsDay::query()->sole()->kept_piastres)->toBe($kept);

    DriverEarningsDay::query()->delete();

    $this->artisan('earnings:rebuild-day', ['driver' => $this->driver->id, 'date' => '2026-10-14'])->assertSuccessful();

    expect(DriverEarningsDay::query()->sole()->kept_piastres)->toBe($kept);
});

it('is the driver’s own and only a driver’s', function () {
    $pax = verifiedPassenger('01112229999', device: 'pax-x');

    test()->flushHeaders()->withToken($pax)->getJson('/api/v1/driver/earnings')->assertNotFound();
    test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/earnings?month=2026-13')->assertStatus(422);
});
