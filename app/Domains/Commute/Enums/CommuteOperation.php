<?php

namespace App\Domains\Commute\Enums;

enum CommuteOperation: string
{
    case Running = 'running';
    case Paused = 'paused';
    case Stopped = 'stopped';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Running => [self::Paused, self::Stopped],
            self::Paused => [self::Running, self::Stopped],
            self::Stopped => [self::Running],
        }, true);
    }
}
