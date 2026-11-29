<?php

namespace App\Domains\Identity\Enums;

enum PhotoStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Approved, self::Rejected], true),
            self::Approved, self::Rejected => $next === self::Pending,
        };
    }
}
