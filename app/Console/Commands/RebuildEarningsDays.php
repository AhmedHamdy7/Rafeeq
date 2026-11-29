<?php

namespace App\Console\Commands;

use App\Domains\Driver\Actions\RebuildEarningsDayAction;
use App\Domains\Driver\Support\DriverEarnings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RebuildEarningsDays extends Command
{
    protected $signature = 'earnings:rebuild-day {driver? : a driver user id} {date? : YYYY-MM-DD, Cairo} {--since= : rebuild every driver day from this date}';

    protected $description = 'Recompute the driver_earnings_daily rollup for one driver and day, or every driver day since a date (D-32).';

    public function handle(RebuildEarningsDayAction $action): int
    {
        $since = $this->option('since');

        if (is_string($since) && $since !== '') {
            $from = CarbonImmutable::parse($since, DriverEarnings::TIMEZONE)->startOfDay()->utc();
            $count = 0;

            DB::table('payments')
                ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
                ->where('payments.created_at', '>=', $from)
                ->select(['bookings.driver_profile_id', 'payments.created_at'])
                ->orderBy('payments.created_at')
                ->lazy()
                ->map(fn ($row): string => $row->driver_profile_id.'|'.DriverEarnings::dayOf(CarbonImmutable::parse($row->created_at, 'UTC')))
                ->merge(DB::table('unpaid_rides')
                    ->where(fn ($query) => $query->where('created_at', '>=', $from)->orWhere('settled_at', '>=', $from))
                    ->select(['driver_user_id', 'created_at', 'settled_at'])
                    ->orderBy('id')
                    ->lazy()
                    ->flatMap(fn ($row): array => array_values(array_filter([
                        $row->driver_user_id.'|'.DriverEarnings::dayOf(CarbonImmutable::parse($row->created_at, 'UTC')),
                        $row->settled_at === null ? null : $row->driver_user_id.'|'.DriverEarnings::dayOf(CarbonImmutable::parse($row->settled_at, 'UTC')),
                    ]))))
                ->unique()
                ->each(function (string $key) use ($action, &$count): void {
                    [$driver, $date] = explode('|', $key);
                    $action->execute($driver, $date);
                    $count++;
                });

            $this->info("Rebuilt {$count} driver days.");

            return self::SUCCESS;
        }

        $driver = $this->argument('driver');
        $date = $this->argument('date');

        if (! is_string($driver) || ! is_string($date)) {
            $this->error('Pass a driver and a date, or --since.');

            return self::INVALID;
        }

        $action->execute($driver, CarbonImmutable::parse($date, DriverEarnings::TIMEZONE)->toDateString());
        $this->info("Rebuilt {$driver} on {$date}.");

        return self::SUCCESS;
    }
}
