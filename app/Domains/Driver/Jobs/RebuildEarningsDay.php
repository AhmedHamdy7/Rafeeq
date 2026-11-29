<?php

namespace App\Domains\Driver\Jobs;

use App\Domains\Driver\Actions\RebuildEarningsDayAction;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RebuildEarningsDay implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 60;

    public function __construct(public readonly string $driverId, public readonly string $date) {}

    public function uniqueId(): string
    {
        return "earnings:{$this->driverId}:{$this->date}";
    }

    public function handle(RebuildEarningsDayAction $action): void
    {
        $action->execute($this->driverId, $this->date);
    }
}
