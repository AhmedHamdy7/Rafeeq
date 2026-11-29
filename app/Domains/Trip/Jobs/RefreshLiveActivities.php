<?php

namespace App\Domains\Trip\Jobs;

use App\Domains\Trip\Support\LiveActivities;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class RefreshLiveActivities implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public string $scheduledTripId) {}

    public function handle(LiveActivities $activities): void
    {
        $activities->refreshTrip($this->scheduledTripId);
    }
}
