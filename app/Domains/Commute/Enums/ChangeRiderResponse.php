<?php

namespace App\Domains\Commute\Enums;

enum ChangeRiderResponse: string
{
    case Keep = 'keep';

    case Leave = 'leave';

    case None = 'none';

    public function forDriver(): string
    {
        return $this === self::None ? 'waiting' : $this->value;
    }

    public function forPassenger(): ?string
    {
        return $this === self::None ? null : $this->value;
    }

    public function canTransitionTo(self $to): bool
    {
        return $to !== self::None;
    }
}
