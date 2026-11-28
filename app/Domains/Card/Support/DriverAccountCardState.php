<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\ValueObjects\Card;
use Carbon\CarbonInterface;

final class DriverAccountCardState
{
    public static function of(DriverCardReason $reason, ?CarbonInterface $updatedAt = null): Card
    {
        $tag = match ($reason) {
            DriverCardReason::FeeOverdue, DriverCardReason::FeeDue, DriverCardReason::PaperEnding, DriverCardReason::PaperExpired,
            DriverCardReason::PhotoRetake, DriverCardReason::SetupUnfinished, DriverCardReason::VerificationUnfinished,
            DriverCardReason::TripPausing, DriverCardReason::RequestNew => CardTag::NeedsYou,
            DriverCardReason::VerificationChecking, DriverCardReason::OpenNoRequest, DriverCardReason::TripPaused,
            DriverCardReason::RidersNeedTrip, DriverCardReason::RequestWaitingRider, DriverCardReason::WaitlistWaiting,
            DriverCardReason::WaitlistOffered => CardTag::Waiting,
            DriverCardReason::DriveLive => CardTag::Live,
            DriverCardReason::DriveToday, DriverCardReason::DriveNext, DriverCardReason::RiderBooked,
            DriverCardReason::RequestAutoBooked, DriverCardReason::RiderCantCome => CardTag::Booked,
            DriverCardReason::DriveDone, DriverCardReason::FeePaid, DriverCardReason::RatingReceived,
            DriverCardReason::RequestExpired => CardTag::Done,
        };

        return new Card($tag, $reason, 0, null, CardPriority::forDriver($reason), $updatedAt);
    }
}
