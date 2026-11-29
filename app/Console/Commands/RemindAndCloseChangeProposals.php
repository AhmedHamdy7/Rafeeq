<?php

namespace App\Console\Commands;

use App\Domains\Commute\Actions\RemindAndCloseChangeProposalsAction;
use Illuminate\Console\Command;

final class RemindAndCloseChangeProposals extends Command
{
    protected $signature = 'proposals:remind-and-close';

    protected $description = 'Ask riders who booked after a time change was sent, remind unanswered riders, count silence as leaving, and apply changes on their start date (P-31).';

    public function handle(RemindAndCloseChangeProposalsAction $action): int
    {
        $done = $action->execute();

        $this->info("Asked {$done['asked']}, reminded {$done['reminded']}, closed {$done['closed']} answers; applied {$done['applied']} changes.");

        return self::SUCCESS;
    }
}
