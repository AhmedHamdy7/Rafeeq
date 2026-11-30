<?php

namespace App\Domains\Booking\Jobs;

use App\Domains\Booking\Support\StoredRouteImpact;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshRouteImpacts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 60;

    public function __construct(public readonly string $commuteOfferId) {}

    public function uniqueId(): string
    {
        return "route-impacts:{$this->commuteOfferId}";
    }

    public function handle(StoredRouteImpact $impacts): void
    {
        $impacts->refresh($this->commuteOfferId);
    }
}
