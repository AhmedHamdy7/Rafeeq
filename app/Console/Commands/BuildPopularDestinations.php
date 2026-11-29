<?php

namespace App\Console\Commands;

use App\Domains\Geo\Actions\BuildPopularDestinationsAction;
use Illuminate\Console\Command;

final class BuildPopularDestinations extends Command
{
    protected $signature = 'places:build-popular';

    protected $description = 'Rebuild the "Popular on YuGo" table: published trips per origin cell and destination place (P-02).';

    public function handle(BuildPopularDestinationsAction $action): int
    {
        $this->info('Built '.$action->execute().' popular destination rows.');

        return self::SUCCESS;
    }
}
