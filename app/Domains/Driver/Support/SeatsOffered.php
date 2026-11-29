<?php

namespace App\Domains\Driver\Support;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;

final class SeatsOffered
{
    public static function by(string $driverUserId): ?int
    {
        $seats = CommuteOffer::query()
            ->where('driver_profile_id', $driverUserId)
            ->where('direction', CommuteDirection::Going->value)
            ->whereNot('status', CommuteOfferStatus::Archived->value)
            ->whereNotNull('seats_total')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->value('seats_total');

        return $seats === null ? null : (int) $seats;
    }
}
