<?php

namespace App\Console\Commands;

use App\Domains\Trip\Actions\EveningCheckAction;
use Illuminate\Console\Command;

final class RunEveningCheck extends Command
{
    protected $signature = 'attendance:evening-check';

    protected $description = 'Ask riders at 21:00 whether they ride tomorrow, and send drivers tomorrow’s summary at 22:00';

    public function handle(EveningCheckAction $action): int
    {
        $counts = $action->sweep();

        $this->info(sprintf('Asked %d rider(s), summarised %d drive(s).', $counts['riders'], $counts['drivers']));

        return self::SUCCESS;
    }
}
