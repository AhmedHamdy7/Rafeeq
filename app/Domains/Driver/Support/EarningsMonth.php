<?php

namespace App\Domains\Driver\Support;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Driver\Models\DriverEarningsDay;
use App\Domains\Payment\Enums\PaymentTransactionStatus;
use App\Domains\Payment\Enums\PaymentTransactionType;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Support\SettlementWeek;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class EarningsMonth
{
    public const int PAGE = 20;

    /**
     * @return array{month: string, keptPiastres: int, rides: int, weeks: list<array{from: string, to: string, keptPiastres: int, soFar: bool}>}
     */
    public static function totals(string $driverId, CarbonImmutable $month): array
    {
        $first = $month->startOfMonth();
        $last = $month->endOfMonth();
        $today = CarbonImmutable::now(DriverEarnings::TIMEZONE)->toDateString();

        $days = DriverEarningsDay::query()
            ->where('driver_id', $driverId)
            ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
            ->get(['date', 'kept_piastres', 'rides'])
            ->mapWithKeys(fn (DriverEarningsDay $day): array => [$day->date->toDateString() => $day]);

        $weeks = [];

        for ($start = SettlementWeek::startOf($first); $start->lte($last); $start = $start->addWeek()) {
            $from = $start->lt($first) ? $first->toDateString() : $start->toDateString();
            $end = $start->addDays(6);
            $to = $end->gt($last) ? $last->toDateString() : $end->toDateString();

            if ($from > $today) {
                break;
            }

            $weeks[] = [
                'from' => $from,
                'to' => $to,
                'keptPiastres' => (int) $days->filter(fn (DriverEarningsDay $day, string $date): bool => $date >= $from && $date <= $to)->sum('kept_piastres'),
                'soFar' => $today >= $from && $today <= $to,
            ];
        }

        return [
            'month' => $first->format('Y-m'),
            'keptPiastres' => (int) $days->sum('kept_piastres'),
            'rides' => (int) $days->sum('rides'),
            'weeks' => $weeks,
        ];
    }

    /**
     * @return array{items: list<array{tripId: string, date: string, leg: string, riders: int, keptPiastres: int}>, nextCursor: string|null}
     */
    public static function pastDrives(string $driverId, CarbonImmutable $month, ?string $cursor, int $perPage = self::PAGE): array
    {
        $paid = fn ($query) => $query
            ->from('payments')
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->whereColumn('bookings.scheduled_trip_id', 'scheduled_trips.id')
            ->where('payments.type', PaymentTransactionType::Charge->value)
            ->whereIn('payments.status', [PaymentTransactionStatus::SettledOffline->value, PaymentTransactionStatus::Captured->value]);

        $page = DB::table('scheduled_trips')
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->where('commute_offers.driver_profile_id', $driverId)
            ->whereBetween('scheduled_trips.trip_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->whereExists(fn ($query) => $paid($query)->select(DB::raw(1)))
            ->select(['scheduled_trips.id', 'scheduled_trips.trip_date', 'scheduled_trips.departure_at', 'commute_offers.direction'])
            ->selectSub(fn ($query) => $paid($query)->selectRaw('COUNT(*)'), 'riders')
            ->selectSub(fn ($query) => $paid($query)->selectRaw('COALESCE(SUM(payments.driver_amount_piastres), 0)'), 'shares')
            ->selectSub(fn ($query) => $query
                ->from('unpaid_rides')
                ->join('bookings', 'bookings.id', '=', 'unpaid_rides.booking_id')
                ->whereColumn('bookings.scheduled_trip_id', 'scheduled_trips.id')
                ->where('unpaid_rides.status', '!=', UnpaidRideStatus::Overturned->value)
                ->selectRaw('COALESCE(SUM(unpaid_rides.amount_piastres), 0)'), 'unpaid')
            ->orderByDesc('scheduled_trips.departure_at')
            ->orderByDesc('scheduled_trips.id')
            ->cursorPaginate(max(1, min($perPage, 50)), cursorName: 'cursor', cursor: $cursor);

        return [
            'items' => collect($page->items())->map(fn ($row): array => [
                'tripId' => (string) $row->id,
                'date' => CarbonImmutable::parse($row->trip_date)->toDateString(),
                'leg' => $row->direction === CommuteDirection::Return->value ? 'return' : 'going',
                'riders' => (int) $row->riders,
                'keptPiastres' => (int) $row->shares - (int) $row->unpaid,
            ])->values()->all(),
            'nextCursor' => $page->nextCursor()?->encode(),
        ];
    }
}
