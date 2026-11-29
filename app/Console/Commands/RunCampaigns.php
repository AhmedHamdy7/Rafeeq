<?php

namespace App\Console\Commands;

use App\Domains\Campaign\Support\CampaignRunner;
use Illuminate\Console\Command;

/**
 * Sends the campaigns that are due (the dashboard's Campaigns page). Scheduled every five
 * minutes; safe to run more often, because every send is claimed once (CampaignRunner).
 */
final class RunCampaigns extends Command
{
    protected $signature = 'campaigns:run';

    protected $description = 'Send the notification campaigns that are due now.';

    public function handle(CampaignRunner $runner): int
    {
        $reached = $runner->runDue();

        $this->info("Campaigns sent to {$reached} member(s).");

        return self::SUCCESS;
    }
}
