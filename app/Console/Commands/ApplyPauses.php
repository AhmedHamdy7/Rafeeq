<?php

namespace App\Console\Commands;

use App\Domains\Commute\Actions\ApplyPauseAction;
use Illuminate\Console\Command;

final class ApplyPauses extends Command
{
    protected $signature = 'commutes:apply-pauses';

    protected $description = 'Start the pauses whose first day off has come: drives stop and the seats from that day are freed (D-29).';

    public function handle(ApplyPauseAction $action): int
    {
        $applied = $action->due();

        $this->info("Applied {$applied} pauses.");

        return self::SUCCESS;
    }
}
