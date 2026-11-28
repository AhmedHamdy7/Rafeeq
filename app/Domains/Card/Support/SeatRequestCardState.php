<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use Carbon\CarbonInterface;

final class SeatRequestCardState
{
    public static function forPassenger(SeatRequestStatus $status, ?CarbonInterface $updatedAt = null): Card
    {
        return match ($status) {
            SeatRequestStatus::Pending => new Card(CardTag::Waiting, PassengerCardReason::WaitingForDriver, 0, null, CardPriority::WAITING, $updatedAt),
            SeatRequestStatus::Waitlisted => new Card(CardTag::Waiting, PassengerCardReason::OnWaitingList, 0, CardStep::WaitingList, CardPriority::WAITING, $updatedAt),
            SeatRequestStatus::Counteroffered => new Card(CardTag::NeedsYou, PassengerCardReason::PickupSuggested, 0, CardStep::YourAnswer, CardPriority::NEEDS_YOU, $updatedAt),
            SeatRequestStatus::Approved => new Card(CardTag::Booked, PassengerCardReason::Accepted, 1, null, CardPriority::ANSWER, $updatedAt),
            SeatRequestStatus::Rejected => new Card(CardTag::Done, PassengerCardReason::Declined, 0, CardStep::Declined, CardPriority::ANSWER, $updatedAt),
            SeatRequestStatus::Expired, SeatRequestStatus::ClosedDatePassed => new Card(CardTag::Done, PassengerCardReason::NoAnswer, 0, CardStep::NoAnswer, CardPriority::ANSWER, $updatedAt),
            SeatRequestStatus::Withdrawn, SeatRequestStatus::CounterofferDeclined, SeatRequestStatus::Ended => new Card(CardTag::Done, PassengerCardReason::ClosedByYou, 0, CardStep::Closed, CardPriority::ANSWER, $updatedAt),
            SeatRequestStatus::CommuteArchived => new Card(CardTag::Done, PassengerCardReason::TripDeleted, 0, CardStep::Closed, CardPriority::ANSWER, $updatedAt),
            SeatRequestStatus::TermsChanged => new Card(CardTag::Done, PassengerCardReason::TimeChange, 0, CardStep::Closed, CardPriority::ANSWER, $updatedAt),
        };
    }

    public static function forDriver(SeatRequestStatus $status, ?CarbonInterface $updatedAt = null): Card
    {
        return match ($status) {
            SeatRequestStatus::Pending => self::driver(CardTag::NeedsYou, DriverCardReason::RequestNew, 0, null, $updatedAt),
            SeatRequestStatus::Counteroffered => new Card(CardTag::Waiting, DriverCardReason::RequestWaitingRider, 2, null, CardPriority::forDriver(DriverCardReason::RequestWaitingRider), $updatedAt, CardStep::waitingForRider()),
            SeatRequestStatus::Waitlisted => self::driver(CardTag::Waiting, DriverCardReason::WaitlistWaiting, 0, CardStep::WaitingList, $updatedAt),
            SeatRequestStatus::Approved => self::driver(CardTag::Booked, DriverCardReason::RiderBooked, 1, null, $updatedAt),
            SeatRequestStatus::Expired, SeatRequestStatus::ClosedDatePassed => self::driver(CardTag::Done, DriverCardReason::RequestExpired, 0, CardStep::NoAnswer, $updatedAt),
            SeatRequestStatus::Rejected => self::driver(CardTag::Done, DriverCardReason::RequestExpired, 0, CardStep::Declined, $updatedAt),
            SeatRequestStatus::Withdrawn, SeatRequestStatus::CounterofferDeclined, SeatRequestStatus::Ended,
            SeatRequestStatus::CommuteArchived, SeatRequestStatus::TermsChanged => self::driver(CardTag::Done, DriverCardReason::RequestExpired, 0, CardStep::Closed, $updatedAt),
        };
    }

    private static function driver(CardTag $tag, DriverCardReason $reason, int $stepIndex, ?CardStep $label, ?CarbonInterface $updatedAt): Card
    {
        return new Card($tag, $reason, $stepIndex, $label, CardPriority::forDriver($reason), $updatedAt);
    }
}
