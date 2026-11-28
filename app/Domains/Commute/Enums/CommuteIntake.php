<?php

namespace App\Domains\Commute\Enums;

enum CommuteIntake: string
{
    case Open = 'open';
    case PausedForFee = 'paused_for_fee';
    case PausedForPause = 'paused_for_pause';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Open => [self::PausedForFee, self::PausedForPause],
            self::PausedForFee => [self::Open, self::PausedForPause],
            self::PausedForPause => [self::Open, self::PausedForFee],
        }, true);
    }
}
