<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Models\DriverEarningsDay;
use App\Domains\Driver\Support\DriverEarnings;
use App\Domains\Payment\Enums\PaymentTransactionStatus;
use App\Domains\Payment\Enums\PaymentTransactionType;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class RebuildEarningsDayAction
{
    public function execute(string $driverId, string $date): ?DriverEarningsDay
    {
        $from = CarbonImmutable::parse($date, DriverEarnings::TIMEZONE)->startOfDay()->utc();
        $until = $from->addDay();

        $payments = DB::table('payments')
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->where('bookings.driver_profile_id', $driverId)
            ->where(fn ($query) => $query
                ->where(fn ($charge) => $charge
                    ->where('payments.type', PaymentTransactionType::Charge->value)
                    ->whereIn('payments.status', [PaymentTransactionStatus::SettledOffline->value, PaymentTransactionStatus::Captured->value, PaymentTransactionStatus::Refunded->value]))
                ->orWhere(fn ($refund) => $refund
                    ->where('payments.type', '!=', PaymentTransactionType::Charge->value)
                    ->whereNotIn('payments.status', [PaymentTransactionStatus::Failed->value, PaymentTransactionStatus::Pending->value])))
            ->where('payments.created_at', '>=', $from)
            ->where('payments.created_at', '<', $until)
            ->selectRaw('COALESCE(SUM(CASE WHEN payments.type = ? THEN payments.driver_amount_piastres ELSE -payments.driver_amount_piastres END), 0) AS kept', [PaymentTransactionType::Charge->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN payments.type = ? THEN 1 ELSE 0 END), 0) AS rides', [PaymentTransactionType::Charge->value])
            ->first();

        $reported = (int) DB::table('unpaid_rides')
            ->where('driver_user_id', $driverId)
            ->where('status', '!=', UnpaidRideStatus::Overturned->value)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->sum('amount_piastres');

        $collected = (int) DB::table('unpaid_rides')
            ->where('driver_user_id', $driverId)
            ->whereIn('status', [UnpaidRideStatus::Collected->value, UnpaidRideStatus::MovedToDebt->value])
            ->where('settled_at', '>=', $from)
            ->where('settled_at', '<', $until)
            ->sum('amount_piastres');

        $kept = (int) $payments->kept - $reported + $collected;
        $rides = (int) $payments->rides;

        if ($kept === 0 && $rides === 0) {
            DriverEarningsDay::query()->where('driver_id', $driverId)->whereDate('date', $date)->delete();

            return null;
        }

        DriverEarningsDay::query()->upsert(
            [[
                'id' => (string) str()->ulid(),
                'driver_id' => $driverId,
                'date' => $date,
                'kept_piastres' => $kept,
                'rides' => $rides,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['driver_id', 'date'],
            ['kept_piastres', 'rides', 'updated_at'],
        );

        return DriverEarningsDay::query()->where('driver_id', $driverId)->whereDate('date', $date)->first();
    }
}
