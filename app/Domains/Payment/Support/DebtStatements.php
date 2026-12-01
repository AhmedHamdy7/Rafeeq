<?php

namespace App\Domains\Payment\Support;

use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DebtStatements
{
    public const int WEEKS = 8;

    /**
     * @return list<array{weekOf: string, from: string, to: string, dueAt: string, totalPiastres: int, paidPiastres: int, status: string, drives: int, riders: int, firstDriveDate: string|null, lastDriveDate: string|null, payments: list<array{id: string, method: string|null, at: string, amountPiastres: int, status: string, reasonCode: string|null, note: string|null}>}>
     */
    public static function weeks(string $userId, DebtSide $side, string $weekOf, int $count = self::WEEKS): array
    {
        $oldest = SettlementWeek::shift($weekOf, -($count - 1));
        $balance = DebtLedger::balanceOf($userId, $side);

        $added = DB::table('debt_entries')
            ->where('user_id', $userId)
            ->where('side', $side->value)
            ->where('amount_piastres', '>', 0)
            ->where('week_of', '>=', $oldest)
            ->groupBy('week_of')
            ->selectRaw('week_of, SUM(amount_piastres) as total')
            ->pluck('total', 'week_of')
            ->mapWithKeys(fn ($total, $week): array => [CarbonImmutable::parse((string) $week)->toDateString() => (int) $total])
            ->all();

        $drives = DB::table('debt_entries')
            ->join('bookings', 'bookings.id', '=', 'debt_entries.booking_id')
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->where('debt_entries.user_id', $userId)
            ->where('debt_entries.side', $side->value)
            ->where('debt_entries.type', DebtEntryType::Commission->value)
            ->whereBetween('debt_entries.week_of', [$oldest, $weekOf])
            ->groupBy('debt_entries.week_of')
            ->selectRaw('debt_entries.week_of as week, COUNT(DISTINCT bookings.scheduled_trip_id) as drives, COUNT(*) as riders, MIN(scheduled_trips.trip_date) as first_drive, MAX(scheduled_trips.trip_date) as last_drive')
            ->get()
            ->keyBy(fn ($row): string => CarbonImmutable::parse((string) $row->week)->toDateString());

        $from = CarbonImmutable::parse($oldest, SettlementWeek::TIMEZONE)->startOfDay();
        $until = CarbonImmutable::parse($weekOf, SettlementWeek::TIMEZONE)->addWeek()->startOfDay();

        $payments = DebtPayment::query()
            ->where('user_id', $userId)
            ->where('side', $side->value)
            ->where('created_at', '>=', $from->utc())
            ->where('created_at', '<', $until->utc())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (DebtPayment $payment): string => SettlementWeek::weekOf($payment->created_at));

        $weeks = [];

        for ($week = $weekOf; $week >= $oldest; $week = SettlementWeek::shift($week, -1)) {
            $total = $added[$week] ?? 0;
            $after = array_sum(array_filter($added, fn (int $sum, string $w): bool => $w > $week, ARRAY_FILTER_USE_BOTH));
            $afterOrAt = $after + $total;
            $unpaid = max(0, $balance - $after) - max(0, $balance - $afterOrAt);
            $unpaid = min($total, max(0, $unpaid));

            $weeks[] = [
                'weekOf' => $week,
                'from' => $week,
                'to' => CarbonImmutable::parse($week)->addDays(6)->toDateString(),
                'dueAt' => SettlementWeek::dueAt($week)->utc()->toIso8601String(),
                'totalPiastres' => $total,
                'paidPiastres' => $total - $unpaid,
                'status' => match (true) {
                    $unpaid === 0 => 'paid',
                    $unpaid === $total => 'open',
                    default => 'part_paid',
                },
                'drives' => (int) ($drives[$week]->drives ?? 0),
                'riders' => (int) ($drives[$week]->riders ?? 0),
                'firstDriveDate' => isset($drives[$week]->first_drive) ? CarbonImmutable::parse((string) $drives[$week]->first_drive)->toDateString() : null,
                'lastDriveDate' => isset($drives[$week]->last_drive) ? CarbonImmutable::parse((string) $drives[$week]->last_drive)->toDateString() : null,
                'payments' => ($payments[$week] ?? collect())->map(fn (DebtPayment $payment): array => [
                    'id' => (string) $payment->id,
                    'method' => $payment->payment_method_id,
                    'at' => $payment->created_at->utc()->toIso8601String(),
                    'amountPiastres' => (int) $payment->amount_piastres,
                    'status' => $payment->status->value,
                    'reasonCode' => $payment->reason_code,
                    'note' => $payment->decision_note,
                ])->values()->all(),
            ];
        }

        return $weeks;
    }
}
