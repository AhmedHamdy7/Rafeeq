<?php

namespace App\Domains\Card\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class NextBoundary
{
    private ?CarbonImmutable $at = null;

    public function offer(?CarbonInterface $at): void
    {
        if ($at === null || ! $at->isFuture()) {
            return;
        }

        $at = CarbonImmutable::instance($at)->utc();

        if ($this->at === null || $at->lt($this->at)) {
            $this->at = $at;
        }
    }

    public function at(): ?CarbonImmutable
    {
        return $this->at;
    }

    public function reset(): void
    {
        $this->at = null;
    }
}
