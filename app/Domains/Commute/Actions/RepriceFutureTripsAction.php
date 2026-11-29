<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\PaymentStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\PricingSettings;
use App\Domains\Commute\Support\SeatPriceQuote;
use App\Domains\Driver\Enums\VehicleTier;
use Illuminate\Support\Facades\DB;

final readonly class RepriceFutureTripsAction
{
    /**
     * @return array{trips: int, bookings: int}
     */
    public function execute(): array
    {
        $rate = PricingSettings::commissionRatePercent();
        $minimum = PricingSettings::minCommissionPiastres();
        $done = ['trips' => 0, 'bookings' => 0];

        ScheduledTrip::query()
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->whereIn('commute_offer_id', DB::table('commute_offers')
                ->where('status', '!=', CommuteOfferStatus::Archived->value)
                ->select('id'))
            ->where(fn ($query) => $query
                ->whereNull('pricing_commission_rate_percent')
                ->orWhere('pricing_commission_rate_percent', '!=', $rate)
                ->orWhereNull('pricing_min_commission_piastres')
                ->orWhere('pricing_min_commission_piastres', '!=', $minimum))
            ->orderBy('id')
            ->select('id')
            ->chunkById(200, function ($trips) use ($rate, $minimum, &$done): void {
                foreach ($trips as $trip) {
                    $bookings = $this->reprice((string) $trip->id, $rate, $minimum);

                    if ($bookings !== null) {
                        $done['trips']++;
                        $done['bookings'] += $bookings;
                    }
                }
            });

        return $done;
    }

    private function reprice(string $tripId, int $rate, int $minimum): ?int
    {
        return DB::transaction(function () use ($tripId, $rate, $minimum): ?int {
            $trip = ScheduledTrip::query()->whereKey($tripId)->lockForUpdate()->first();

            if ($trip === null
                || $trip->status !== ScheduledTripStatus::Scheduled
                || ! $trip->departure_at->isFuture()
                || ($trip->pricing_commission_rate_percent === $rate && $trip->pricing_min_commission_piastres === $minimum)) {
                return null;
            }

            $quote = $trip->pricing_route_distance_meters === null || $trip->pricing_km_rate_piastres === null
                ? null
                : SeatPriceQuote::compute(
                    routeDistanceMeters: (int) $trip->pricing_route_distance_meters,
                    tier: $trip->pricing_vehicle_tier ?? VehicleTier::Standard,
                    kmRatePiastres: (int) $trip->pricing_km_rate_piastres,
                    approvedSeats: $trip->pricing_approved_seats,
                    minSeatDivisor: max(1, (int) $trip->pricing_seat_divisor),
                    commissionRatePercent: $rate,
                    minCommissionPiastres: $minimum,
                    roundingStepPiastres: max(1, (int) $trip->pricing_rounding_step_piastres),
                );

            if ($quote !== null) {
                $trip->forceFill($quote->toTripColumns());
            } else {
                [$commission, $share] = SeatPriceQuote::split((int) $trip->seat_price_piastres, $rate, $minimum);
                $trip->forceFill([
                    'driver_share_piastres' => $share,
                    'commission_piastres' => $commission,
                    'pricing_commission_rate_percent' => $rate,
                    'pricing_min_commission_piastres' => $minimum,
                ]);
            }

            $trip->plan_version = (int) $trip->plan_version + 1;
            $trip->save();

            $bookings = Booking::query()
                ->where('scheduled_trip_id', $trip->id)
                ->where('status', BookingStatus::Confirmed->value)
                ->where('payment_status', PaymentStatus::NotDue->value)
                ->lockForUpdate()
                ->get();

            foreach ($bookings as $booking) {
                $seats = max(1, (int) $booking->seats_reserved);
                $price = (int) $booking->price_snapshot_piastres;
                [$perSeat] = SeatPriceQuote::split(intdiv($price, $seats), $rate, $minimum);
                $fee = min($price, $perSeat * $seats);

                $booking->forceFill([
                    'platform_fee_snapshot_piastres' => $fee,
                    'driver_amount_snapshot_piastres' => $price - $fee,
                ])->save();
            }

            return $bookings->count();
        });
    }
}
