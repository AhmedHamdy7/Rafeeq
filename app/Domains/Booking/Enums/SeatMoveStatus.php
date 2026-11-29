<?php

namespace App\Domains\Booking\Enums;

enum SeatMoveStatus: string
{
    case Moved = 'moved';
    case Declined = 'declined';

    public function canTransitionTo(self $next): bool
    {
        return $this === self::Moved && $next === self::Declined;
    }
}
