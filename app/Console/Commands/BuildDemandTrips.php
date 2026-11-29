<?php

namespace App\Console\Commands;

use App\Domains\Matching\Actions\BuildDemandTripsAction;
use Illuminate\Console\Command;

final class BuildDemandTrips extends Command
{
    protected $signature = 'demand:build-trips';

    protected $description = 'Group active demands into the trips riders need (D-42); readers never cluster.';

    public function handle(BuildDemandTripsAction $action): int
    {
        $this->info('Built '.$action->execute().' trips riders need.');

        return self::SUCCESS;
    }
}
