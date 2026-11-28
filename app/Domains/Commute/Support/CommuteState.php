<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;

final class CommuteState
{
    public static function status(?CommuteOffer $offer): ?string
    {
        return $offer?->status === null ? null : strtoupper($offer->status->value);
    }

    /**
     * @return array{commuteStatus: ?string, commuteIntake: ?string, commuteOperation: ?string, commuteOperationReason: ?string}
     */
    public static function fields(?CommuteOffer $offer): array
    {
        return [
            'commuteStatus' => self::status($offer),
            'commuteIntake' => $offer === null ? null : strtoupper(($offer->intake ?? CommuteIntake::Open)->value),
            'commuteOperation' => $offer === null ? null : strtoupper(($offer->operation ?? CommuteOperation::Running)->value),
            'commuteOperationReason' => $offer?->operation_reason?->value,
        ];
    }
}
