<?php

namespace App\Domains\Matching\Jobs;

use App\Domains\Matching\Actions\RefreshDemandPointsAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class RefreshDemandPoints implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $uniqueFor = 60;

    public function handle(RefreshDemandPointsAction $action): void
    {
        $action->execute();
    }
}
