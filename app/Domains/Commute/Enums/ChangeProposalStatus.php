<?php

namespace App\Domains\Commute\Enums;

enum ChangeProposalStatus: string
{
    case Pending = 'pending';

    case Applied = 'applied';

    case Withdrawn = 'withdrawn';

    public function isLive(): bool
    {
        return $this === self::Pending;
    }

    public function canTransitionTo(self $to): bool
    {
        return $this === self::Pending && $to !== self::Pending;
    }
}
