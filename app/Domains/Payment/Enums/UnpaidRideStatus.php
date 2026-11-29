<?php

namespace App\Domains\Payment\Enums;

enum UnpaidRideStatus: string
{
    case Open = 'open';
    case OnHold = 'on_hold';
    case Collected = 'collected';
    case Overturned = 'overturned';
    case MovedToDebt = 'moved_to_debt';

    public function canTransitionTo(self $to): bool
    {
        return match ($this) {
            self::Open => in_array($to, [self::OnHold, self::Collected, self::MovedToDebt], true),
            self::OnHold => in_array($to, [self::Open, self::Overturned], true),
            self::Collected => $to === self::Open,
            self::Overturned, self::MovedToDebt => false,
        };
    }

    public function owesTheDriver(): bool
    {
        return $this === self::Open;
    }
}
