<?php

namespace App\Console\Commands;

use App\Domains\Booking\Actions\ApplyDueSwapsAction;
use Illuminate\Console\Command;

final class ApplyDueSwaps extends Command
{
    protected $signature = 'swaps:apply-due';

    protected $description = 'Apply the swaps whose notice has run: free the leaving rider\'s seats and offer them to the chosen rider first (D-18).';

    public function handle(ApplyDueSwapsAction $action): int
    {
        $applied = $action->due();

        $this->info("Applied {$applied} swaps.");

        return self::SUCCESS;
    }
}
