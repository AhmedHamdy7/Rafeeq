<?php

namespace App\Http\Resources;

use App\Domains\Payment\Actions\SuspendForDebtAction;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtPayment;
use App\Domains\Payment\Support\DebtSettings;
use App\Domains\Payment\Support\DebtStanding;
use App\Domains\Payment\Support\DriverFeeWeek;
use App\Domains\Payment\Support\OpenDisputes;
use App\Domains\Payment\Support\PassengerMonth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where she stands on one of her two debts (PAY-35, PAY-36). Her own, always.
 *
 * Amounts are piastres. A negative `balancePiastres` is a credit she will be discounted next time
 * (PAY-10); it is never paid out.
 *
 * @mixin DebtStanding
 */
final class DebtSideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $driver = $this->side === DebtSide::Driver;
        $disputes = OpenDisputes::listFor($this->userId, $this->side);
        $due = $driver ? $this->severePiastres > 0 : SuspendForDebtAction::passengerIsDue($this->resource);
        $extra = $this->driverFields($driver);
        $passenger = $this->passengerFields($driver);

        return [
            // What she owes now, never below zero.
            'owedPiastres' => $this->owedPiastres(),
            // Signed: positive owed, negative a credit.
            'balancePiastres' => $this->balancePiastres,
            // Driver side: owed from weeks whose Friday has passed (PAY-12). 0 on the passenger side.
            'overduePiastres' => $this->overduePiastres,
            // Late fees inside what she owes now (PAY-13).
            'lateFeePiastres' => $this->lateFeePiastres,
            /*
             * Driver side: the Friday 23:59 Cairo that matters now — the one she missed, or this
             * week's. Null on the passenger side, whose fee rides on her next trip (PAY-16).
             */
            'dueAt' => $driver ? $this->dueAt()->utc()->toIso8601String() : null,
            // Driver side: unpaid past its Friday — no publishing, no new riders (PAY-12).
            'blocked' => $driver && $this->isBlocked(),
            // Suspended for this debt: no driving (PAY-45), or no booking (PAY-46). Paying lifts it.
            'suspended' => $this->suspendedAt !== null,
            'suspendedAt' => $this->suspendedAt?->utc()->toIso8601String(),
            // When the oldest money still unpaid was added — the passenger's 14 days run from here (PAY-17).
            'oldestUnpaidAt' => $this->oldestUnpaidAt?->utc()->toIso8601String(),
            'openDisputes' => $disputes,
            'suspensionOnHold' => $this->suspendedAt === null && $disputes !== [] && $due,
            'owedNowPiastres' => $extra['owedNowPiastres'],
            'projectedByFridayPiastres' => $extra['projectedByFridayPiastres'],
            'rate' => $extra['rate'],
            'commissionPercent' => $extra['commissionPercent'],
            'commissionMinPiastres' => $extra['commissionMinPiastres'],
            'lastPayment' => $extra['lastPayment'],
            'week' => $extra['week'],
            'stopsDrivingAt' => $extra['stopsDrivingAt'],
            'owedOn' => $passenger['owedOn'],
            'thisMonth' => $passenger['thisMonth'],
            'limits' => $passenger['limits'],
        ];
    }

    /**
     * @return array{owedOn: array{bookingId: string, date: string}|null, thisMonth: list<array{date: string, bookingId: string|null, driverFirstName: string|null, kind: string, commitment: string|null, routeLabel: string|null, amountPiastres: int, status: string, disputeBy: string|null, unpaidRideId: string|null, settleDate: string|null}>|null, limits: array{maxDays: int, maxPiastres: int}|null}
     */
    private function passengerFields(bool $driver): array
    {
        if ($driver) {
            return ['owedOn' => null, 'thisMonth' => null, 'limits' => null];
        }

        return [
            'owedOn' => PassengerMonth::owedOn($this->userId),
            'thisMonth' => PassengerMonth::items($this->userId, $this->resource),
            'limits' => [
                'maxDays' => DebtSettings::passengerSuspensionDays(),
                'maxPiastres' => DebtSettings::passengerSuspensionLimitPiastres(),
            ],
        ];
    }

    /**
     * @return array{owedNowPiastres: int, projectedByFridayPiastres: int|null, rate: array{percent: int, minPiastres: int, perRiderPiastres: int|null}|null, commissionPercent: int|null, commissionMinPiastres: int|null, lastPayment: array{amountPiastres: int, at: string, status: string}|null, week: array{from: string, to: string, drives: list<array{tripId: string, date: string, leg: string, riders: list<string>, feePiastres: int, owed: bool}>}|null, stopsDrivingAt: string|null}
     */
    private function driverFields(bool $driver): array
    {
        if (! $driver) {
            return [
                'owedNowPiastres' => $this->owedPiastres() + PassengerMonth::owedRidesPiastres($this->userId),
                'projectedByFridayPiastres' => null,
                'rate' => null,
                'commissionPercent' => null,
                'commissionMinPiastres' => null,
                'lastPayment' => self::lastPayment($this->userId, $this->side),
                'week' => null,
                'stopsDrivingAt' => null,
            ];
        }

        $week = DriverFeeWeek::of($this->userId);
        $rate = DriverFeeWeek::rate($this->userId);

        return [
            'owedNowPiastres' => $this->owedPiastres(),
            'projectedByFridayPiastres' => $this->owedPiastres() + $week->upcomingPiastres,
            'rate' => $rate,
            'commissionPercent' => $rate['percent'],
            'commissionMinPiastres' => $rate['minPiastres'],
            'lastPayment' => self::lastPayment($this->userId, $this->side),
            'week' => ['from' => $week->from, 'to' => $week->to, 'drives' => $week->drives],
            'stopsDrivingAt' => DriverFeeWeek::stopsDrivingAt($this->resource)?->utc()->toIso8601String(),
        ];
    }

    /**
     * @return array{amountPiastres: int, at: string, status: string}|null
     */
    private static function lastPayment(string $userId, DebtSide $side): ?array
    {
        $payment = DebtPayment::query()
            ->where('user_id', $userId)
            ->where('side', $side->value)
            ->latest()
            ->orderByDesc('id')
            ->first(['amount_piastres', 'created_at', 'status']);

        return $payment === null ? null : [
            'amountPiastres' => (int) $payment->amount_piastres,
            'at' => $payment->created_at->utc()->toIso8601String(),
            'status' => $payment->status->value,
        ];
    }
}
