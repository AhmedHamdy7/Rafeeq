<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\DriverCardReason;

final class CardPriority
{
    public const int LIVE = 10;

    public const int TODAY = 12;

    public const int NEEDS_YOU = 20;

    public const int ANSWER = 25;

    public const int BOOKED = 30;

    public const int WAITING = 40;

    public const int WATCHING = 50;

    public const int DONE = 90;

    public static function forDriver(DriverCardReason $reason): int
    {
        return match ($reason) {
            DriverCardReason::DriveLive => 10,
            DriverCardReason::DriveToday => 12,
            DriverCardReason::FeeOverdue => 20,
            DriverCardReason::RequestNew => 21,
            DriverCardReason::PhotoRetake => 22,
            DriverCardReason::FeeDue => 23,
            DriverCardReason::PaperEnding => 24,
            DriverCardReason::SetupUnfinished => 25,
            DriverCardReason::VerificationUnfinished => 26,
            DriverCardReason::TripPausing => 27,
            DriverCardReason::PaperExpired => 28,
            DriverCardReason::DriveNext => 30,
            DriverCardReason::VerificationChecking => 40,
            DriverCardReason::OpenNoRequest => 41,
            DriverCardReason::TripPaused => 42,
            DriverCardReason::RequestWaitingRider, DriverCardReason::WaitlistWaiting, DriverCardReason::WaitlistOffered,
            DriverCardReason::RidersNeedTrip => 45,
            DriverCardReason::RiderBooked, DriverCardReason::RequestAutoBooked, DriverCardReason::RiderCantCome => 50,
            DriverCardReason::RequestExpired, DriverCardReason::DriveDone, DriverCardReason::FeePaid,
            DriverCardReason::RatingReceived => 90,
        };
    }
}
