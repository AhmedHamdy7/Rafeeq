<?php

namespace App\Console\Commands;

use App\Domains\Booking\Actions\WidenSeatOffersAction;
use Illuminate\Console\Command;

final class WidenSwapOffers extends Command
{
    protected $signature = 'swaps:widen-offers';

    protected $description = 'End the head starts that are due and offer those seats to everyone waiting (P-19).';

    public function handle(WidenSeatOffersAction $action): int
    {
        $widened = $action->due();

        $this->info("Widened {$widened} seat offers.");

        return self::SUCCESS;
    }
}
