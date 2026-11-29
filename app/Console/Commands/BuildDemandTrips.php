<?php

namespace App\Console\Commands;

use App\Domains\Matching\Actions\BuildDemandTripsAction;
use App\Domains\Matching\Actions\RefreshDemandPointsAction;
use Illuminate\Console\Command;

final class BuildDemandTrips extends Command
{
    protected $signature = 'demand:build-trips';

    protected $description = 'Group active demands into the trips riders need (D-42); readers never cluster.';

    public function handle(BuildDemandTripsAction $action, RefreshDemandPointsAction $points): int
    {
        $this->info('Built '.$action->execute().' trips riders need and '.$points->execute().' pickup points.');

        return self::SUCCESS;
    }
}
