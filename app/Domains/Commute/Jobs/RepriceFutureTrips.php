<?php

namespace App\Domains\Commute\Jobs;

use App\Domains\Commute\Actions\RepriceFutureTripsAction;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RepriceFutureTrips implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public function handle(RepriceFutureTripsAction $action): void
    {
        $action->execute();
    }
}
