<?php

namespace App\Console\Commands;

use App\Domains\Commute\Actions\RepriceFutureTripsAction;
use Illuminate\Console\Command;

final class RepriceFutureTripsCommand extends Command
{
    protected $signature = 'pricing:reprice-future-trips';

    protected $description = 'Re-price every future drive whose frozen commission differs from the dashboard setting; booked riders keep their seat price (BC-15).';

    public function handle(RepriceFutureTripsAction $action): int
    {
        $done = $action->execute();

        $this->info("Re-priced {$done['trips']} drives and re-split {$done['bookings']} bookings.");

        return self::SUCCESS;
    }
}
