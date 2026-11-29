<?php

use App\Domains\Admin\Actions\UpdatePlatformSettingAction;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\SeatPriceQuote;
use App\Domains\Driver\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'Africa/Cairo'));
    setPlatformSetting('pricing.commission_rate_percent', 10);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trips = ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('departure_at')->get();

    $this->bookingId = approveSeat($this->driverToken, requestSeat(verifiedPassenger('01112223344', device: 'pax-1'), $this->commuteId, [
        'scheduledTripId' => $this->trips[1]->id,
    ])->assertStatus(201)->json('data.id'));
});

it('re-prices every future day on the day staff change the rate; booked riders keep their price and only the split moves', function () {
    $booking = Booking::query()->findOrFail($this->bookingId);
    $price = (int) $booking->price_snapshot_piastres;
    $seat = (int) $this->trips[1]->seat_price_piastres;

    $done = $this->trips[0];
    $done->forceFill(['status' => ScheduledTripStatus::Completed->value])->save();
    $doneBefore = $done->only(['seat_price_piastres', 'commission_piastres', 'pricing_commission_rate_percent']);

    $old = $this->trips[2];
    $oldShare = (int) $old->seat_price_piastres;
    $oldCommission = intdiv($oldShare * 10 + 50, 100);
    $old->forceFill(['seat_price_piastres' => $oldShare + $oldCommission, 'driver_share_piastres' => $oldShare, 'commission_piastres' => $oldCommission])->save();

    app(UpdatePlatformSettingAction::class)->update('pricing.commission_rate_percent', 20, AdminUser::factory()->create(), 'The 20% start date.');

    [$commission, $share] = SeatPriceQuote::split($seat, 20, 800);
    $trip = $this->trips[1]->refresh();
    $booking->refresh();

    expect($trip->pricing_commission_rate_percent)->toBe(20)
        ->and($trip->seat_price_piastres)->toBe($seat)
        ->and($trip->commission_piastres)->toBe($commission)
        ->and($trip->driver_share_piastres)->toBe($share)
        ->and($trip->plan_version)->toBeGreaterThan(0)
        ->and($booking->price_snapshot_piastres)->toBe($price)
        ->and($booking->platform_fee_snapshot_piastres)->toBe(SeatPriceQuote::split($price, 20, 800)[0])
        ->and($booking->platform_fee_snapshot_piastres + $booking->driver_amount_snapshot_piastres)->toBe($price)
        ->and($old->refresh()->seat_price_piastres)->toBe($oldShare)
        ->and($old->seat_price_piastres)->toBeLessThanOrEqual($oldShare + $oldCommission)
        ->and($done->refresh()->only(['seat_price_piastres', 'commission_piastres', 'pricing_commission_rate_percent']))->toBe($doneBefore)
        ->and(ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->where('status', ScheduledTripStatus::Scheduled->value)->where('pricing_commission_rate_percent', '!=', 20)->exists())->toBeFalse();

    $this->artisan('pricing:reprice-future-trips')->expectsOutputToContain('Re-priced 0 drives')->assertSuccessful();
});

it('never makes a booked rider pay more, whatever the new rate', function () {
    $before = Booking::query()->findOrFail($this->bookingId)->price_snapshot_piastres;

    setPlatformSetting('pricing.commission_rate_percent', 50);
    setPlatformSetting('pricing.min_commission_piastres', 5_000);
    $this->artisan('pricing:reprice-future-trips')->assertSuccessful();

    $booking = Booking::query()->findOrFail($this->bookingId);

    expect($booking->price_snapshot_piastres)->toBe($before)
        ->and($booking->platform_fee_snapshot_piastres)->toBeLessThanOrEqual($before)
        ->and($booking->driver_amount_snapshot_piastres)->toBeGreaterThanOrEqual(0)
        ->and($booking->platform_fee_snapshot_piastres + $booking->driver_amount_snapshot_piastres)->toBe($before);
});

it('catches a day missed by the change in the nightly sweep', function () {
    setPlatformSetting('pricing.min_commission_piastres', 1_000);

    expect($this->trips[3]->refresh()->pricing_min_commission_piastres)->not->toBe(1_000);

    $this->artisan('pricing:reprice-future-trips')->assertSuccessful();

    expect($this->trips[3]->refresh()->pricing_min_commission_piastres)->toBe(1_000);
});
