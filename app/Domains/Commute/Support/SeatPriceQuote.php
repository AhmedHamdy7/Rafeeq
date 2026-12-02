<?php

namespace App\Domains\Commute\Support;

use App\Domains\Driver\Enums\VehicleTier;

/**
 * One automatic seat price and every number it came from (P-1, P-2, P-5; PAY-42, PAY-48; D-03).
 *
 *     base       = route km × km rate                          (the whole car)
 *     seat price = base ÷ max(approved seats, min divisor), rounded UP to the step (a whole pound)
 *                  only when there is a fraction
 *     commission = max(rate × seat price, min commission), never more than the seat price
 *     share      = seat price − commission                     (what the driver keeps)
 *
 * The commission comes out of the seat price; the rider pays the seat price and nothing on top.
 *
 * Worked examples at the beta values (20 %, minimum EGP 8; all in `SeatPricingTest`):
 *
 * | Car and trip              | Seat price          | Commission | Driver keeps |
 * |---------------------------|---------------------|------------|--------------|
 * | 3 seats, 40 km Standard   | 100                 | 20         | 80           |
 * | 3 seats, 40 km Comfort    | 133.33 → 134        | 26.80      | 107.20       |
 * | 3 seats, 8 km Standard    | 20                  | 8 (minimum)| 12           |
 *
 * 🔴 The arithmetic runs in **milli-piastres** (1/1000 of a piastre), in integers. Floats would
 * decide "already a whole pound" by accident — 138 can come out as 138.00001 and be charged 139.
 * A milli-piastre is fine enough that the only rounding left is the final step to a whole piastre,
 * below anything a person can pay.
 *
 * 🔴 What is stored: the seat price, the share and the commission in whole **piastres**, with
 * `share = seat − commission`. The commission is rounded to the nearest piastre.
 */
final readonly class SeatPriceQuote
{
    private const int MILLI = 1000;

    private function __construct(
        public int $seatPricePiastres,
        public int $driverSharePiastres,
        public int $commissionPiastres,
        public int $routeDistanceMeters,
        public VehicleTier $tier,
        public int $kmRatePiastres,
        /** What the admin approved; null on a car nobody has reviewed. */
        public ?int $approvedSeats,
        /** What the share was actually divided by: the approved seats, but never under the minimum. */
        public int $seatDivisor,
        public int $commissionRatePercent,
        public int $minCommissionPiastres,
        public int $roundingStepPiastres,
    ) {}

    public static function compute(
        int $routeDistanceMeters,
        VehicleTier $tier,
        int $kmRatePiastres,
        ?int $approvedSeats,
        int $minSeatDivisor,
        int $commissionRatePercent,
        int $minCommissionPiastres,
        int $roundingStepPiastres,
    ): self {
        $divisor = max($approvedSeats ?? 0, $minSeatDivisor, 1);

        $baseMilli = max(0, $routeDistanceMeters) * max(0, $kmRatePiastres);

        $step = max(1, $roundingStepPiastres) * self::MILLI;

        $seatPiastres = intdiv(intdiv(intdiv($baseMilli, $divisor) + $step - 1, $step) * $step, self::MILLI);

        [$commissionPiastres, $sharePiastres] = self::split($seatPiastres, $commissionRatePercent, $minCommissionPiastres);

        return new self(
            seatPricePiastres: $seatPiastres,
            driverSharePiastres: $sharePiastres,
            commissionPiastres: $commissionPiastres,
            routeDistanceMeters: max(0, $routeDistanceMeters),
            tier: $tier,
            kmRatePiastres: $kmRatePiastres,
            approvedSeats: $approvedSeats,
            seatDivisor: $divisor,
            commissionRatePercent: $commissionRatePercent,
            minCommissionPiastres: $minCommissionPiastres,
            roundingStepPiastres: $roundingStepPiastres,
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    public static function split(int $seatPiastres, int $commissionRatePercent, int $minCommissionPiastres): array
    {
        $seat = max(0, $seatPiastres);
        $commission = min($seat, max(intdiv($seat * max(0, $commissionRatePercent) + 50, 100), max(0, $minCommissionPiastres)));

        return [$commission, $seat - $commission];
    }

    /**
     * The columns a generated trip day freezes (PAY-44). The keys are the agreed snapshot names
     * on `scheduled_trips`.
     *
     * @return array<string, int|string|null>
     */
    public function toTripColumns(): array
    {
        return [
            'seat_price_piastres' => $this->seatPricePiastres,
            'driver_share_piastres' => $this->driverSharePiastres,
            'commission_piastres' => $this->commissionPiastres,
            'pricing_route_distance_meters' => $this->routeDistanceMeters,
            'pricing_vehicle_tier' => $this->tier->value,
            'pricing_km_rate_piastres' => $this->kmRatePiastres,
            'pricing_approved_seats' => $this->approvedSeats,
            'pricing_seat_divisor' => $this->seatDivisor,
            'pricing_commission_rate_percent' => $this->commissionRatePercent,
            'pricing_min_commission_piastres' => $this->minCommissionPiastres,
            'pricing_rounding_step_piastres' => $this->roundingStepPiastres,
        ];
    }
}
