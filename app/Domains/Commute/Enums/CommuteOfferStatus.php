<?php

namespace App\Domains\Commute\Enums;

enum CommuteOfferStatus: string
{
    case Draft = 'draft';
    case AwaitingVerification = 'awaiting_verification';
    case Active = 'active';
    case Archived = 'archived';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Draft => [self::AwaitingVerification, self::Active, self::Archived],
            self::AwaitingVerification => [self::Active, self::Draft, self::Archived],
            self::Active => [self::Archived],
            self::Archived => [],
        }, true);
    }
}
