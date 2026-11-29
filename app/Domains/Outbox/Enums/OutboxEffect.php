<?php

namespace App\Domains\Outbox\Enums;

use App\Domains\Commute\Actions\FinishCommuteDeletionAction;
use App\Domains\Outbox\Contracts\AppliesEffect;
use App\Domains\Outbox\Effects\ChargeDriverFeeEffect;
use App\Domains\Outbox\Effects\RecordReliabilityEventEffect;

enum OutboxEffect: string
{
    case DriverFee = 'driver_fee';
    case ReliabilityEvent = 'reliability_event';
    case CommuteDeletion = 'commute_deletion';

    /**
     * @return class-string<AppliesEffect>
     */
    public function handler(): string
    {
        return match ($this) {
            self::DriverFee => ChargeDriverFeeEffect::class,
            self::ReliabilityEvent => RecordReliabilityEventEffect::class,
            self::CommuteDeletion => FinishCommuteDeletionAction::class,
        };
    }
}
