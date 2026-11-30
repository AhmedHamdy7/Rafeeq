<?php

namespace App\Domains\Commute\Support;

use App\Domains\Driver\Enums\VehicleTier;
use App\Domains\Driver\Models\Vehicle;

/**
 * The automatic seat price for a route in a car, at TODAY's settings (P-1, P-2; PAY-42).
 *
 * The one place that reads the pricing settings and the car's review together. Call it when a
 * day is generated or a price is previewed — never to describe a day that already exists, which
 * carries its own frozen quote (PAY-44).
 */
final class SeatPricing
{
    public static function quote(int $routeDistanceMeters, ?Vehicle $vehicle): SeatPriceQuote
    {
        $tier = $vehicle?->tierOrDefault() ?? VehicleTier::Standard;

        return SeatPriceQuote::compute(
            routeDistanceMeters: $routeDistanceMeters,
            tier: $tier,
            kmRatePiastres: PricingSettings::kmRatePiastres($tier),
            approvedSeats: $vehicle?->approved_seats,
            minSeatDivisor: PricingSettings::minSeatDivisor(),
            commissionRatePercent: PricingSettings::commissionRatePercent(),
            minCommissionPiastres: PricingSettings::minCommissionPiastres(),
            roundingStepPiastres: PricingSettings::roundingStepPiastres(),
        );
    }

    public const int EXAMPLE_SEAT_PIASTRES = 8_500;

    /**
     * @return array{share: int, commission: int, seat: int}
     */
    public static function exampleAtRate(int $commissionRatePercent): array
    {
        [$commission, $share] = SeatPriceQuote::split(self::EXAMPLE_SEAT_PIASTRES, $commissionRatePercent, PricingSettings::minCommissionPiastres());

        return ['share' => $share, 'commission' => $commission, 'seat' => self::EXAMPLE_SEAT_PIASTRES];
    }
}
