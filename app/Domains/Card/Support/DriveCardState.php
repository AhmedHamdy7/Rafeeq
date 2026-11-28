<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use Carbon\CarbonInterface;

final class DriveCardState
{
    public static function forDriver(ScheduledTripStatus $status, bool $isToday, ?CarbonInterface $updatedAt = null): Card
    {
        return match ($status) {
            ScheduledTripStatus::Preparing, ScheduledTripStatus::EnRoute, ScheduledTripStatus::InProgress => self::card(CardTag::Live, DriverCardReason::DriveLive, 2, null, $updatedAt),
            ScheduledTripStatus::Scheduled => $isToday
                ? self::card(CardTag::Booked, DriverCardReason::DriveToday, 2, null, $updatedAt)
                : self::card(CardTag::Booked, DriverCardReason::DriveNext, 1, null, $updatedAt),
            ScheduledTripStatus::Completed => self::card(CardTag::Done, DriverCardReason::DriveDone, 3, null, $updatedAt),
            ScheduledTripStatus::Cancelled, ScheduledTripStatus::Expired => self::card(CardTag::Done, DriverCardReason::DriveDone, 2, CardStep::Cancelled, $updatedAt),
        };
    }

    private static function card(CardTag $tag, DriverCardReason $reason, int $stepIndex, ?CardStep $label, ?CarbonInterface $updatedAt): Card
    {
        return new Card($tag, $reason, $stepIndex, $label, CardPriority::forDriver($reason), $updatedAt);
    }
}
