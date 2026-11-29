<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\DisplacementReason;
use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use Carbon\CarbonInterface;

final class BookingCardState
{
    public const string PHASE_SCHEDULED = 'scheduled';

    public const string PHASE_EN_ROUTE = 'driver_en_route';

    public const string PHASE_ARRIVED = 'driver_arrived';

    public const string PHASE_ON_BOARD = 'on_board';

    public const string PHASE_DELAYED = 'driver_delayed';

    public static function forPassenger(
        BookingStatus $status,
        string $phase = self::PHASE_SCHEDULED,
        bool $isToday = false,
        bool $disputeOpen = false,
        ?DisplacementReason $displacement = null,
        ?CarbonInterface $updatedAt = null,
        bool $pausing = false,
    ): Card {
        return match ($status) {
            BookingStatus::Pending => new Card(CardTag::Waiting, PassengerCardReason::WaitingForDriver, 0, null, CardPriority::WAITING, $updatedAt),
            BookingStatus::Confirmed => $pausing && $phase === self::PHASE_SCHEDULED && ! $isToday
                ? new Card(CardTag::Booked, PassengerCardReason::TripPausing, 1, null, CardPriority::BOOKED, $updatedAt)
                : self::confirmed($phase, $isToday, $updatedAt),
            BookingStatus::Completed, BookingStatus::EndedEarly => new Card(CardTag::Done, PassengerCardReason::Arrived, 3, null, CardPriority::ANSWER, $updatedAt),
            BookingStatus::CancelledByPassenger => new Card(CardTag::Done, PassengerCardReason::CancelledByYou, 2, CardStep::Cancelled, CardPriority::DONE, $updatedAt),
            BookingStatus::CancelledByDriver => new Card(
                CardTag::Done,
                $displacement === DisplacementReason::CommuteDeleted ? PassengerCardReason::TripDeleted : PassengerCardReason::DriverCancelled,
                2,
                CardStep::Cancelled,
                CardPriority::ANSWER,
                $updatedAt,
            ),
            BookingStatus::Expired => new Card(CardTag::Done, PassengerCardReason::DriverCancelled, 2, CardStep::Cancelled, CardPriority::ANSWER, $updatedAt),
            BookingStatus::RemovedBySwap => new Card(CardTag::Done, PassengerCardReason::SeatSwappedOut, 2, CardStep::Cancelled, CardPriority::ANSWER, $updatedAt),
            BookingStatus::ExitedDueToDriverDelay => new Card(CardTag::Done, PassengerCardReason::DriverRunningLate, 2, CardStep::Cancelled, CardPriority::ANSWER, $updatedAt),
            BookingStatus::NoShow => $disputeOpen
                ? new Card(CardTag::Waiting, PassengerCardReason::CheckingDispute, 2, CardStep::Checking, CardPriority::WAITING, $updatedAt)
                : new Card(CardTag::Done, PassengerCardReason::Missed, 2, CardStep::Missed, CardPriority::ANSWER, $updatedAt),
        };
    }

    public static function forDriver(BookingStatus $status, bool $cantCome = false, ?CarbonInterface $updatedAt = null): Card
    {
        if ($status === BookingStatus::Confirmed && $cantCome) {
            return new Card(CardTag::Booked, DriverCardReason::RiderCantCome, 2, null, CardPriority::forDriver(DriverCardReason::RiderCantCome), $updatedAt);
        }

        return match ($status) {
            BookingStatus::Pending, BookingStatus::Confirmed => new Card(CardTag::Booked, DriverCardReason::RiderBooked, 1, null, CardPriority::forDriver(DriverCardReason::RiderBooked), $updatedAt),
            default => new Card(CardTag::Done, DriverCardReason::DriveDone, 3, $status === BookingStatus::Completed || $status === BookingStatus::EndedEarly ? null : CardStep::Cancelled, CardPriority::forDriver(DriverCardReason::DriveDone), $updatedAt),
        };
    }

    private static function confirmed(string $phase, bool $isToday, ?CarbonInterface $updatedAt): Card
    {
        return match ($phase) {
            self::PHASE_ON_BOARD => new Card(CardTag::Live, PassengerCardReason::OnBoard, 2, null, CardPriority::LIVE, $updatedAt),
            self::PHASE_ARRIVED => new Card(CardTag::Live, PassengerCardReason::DriverWaiting, 2, null, CardPriority::LIVE, $updatedAt),
            self::PHASE_EN_ROUTE => new Card(CardTag::Live, PassengerCardReason::DriverOnTheWay, 2, null, CardPriority::LIVE, $updatedAt),
            self::PHASE_DELAYED => new Card(CardTag::Live, PassengerCardReason::DriverRunningLate, 2, CardStep::RunningLate, CardPriority::LIVE, $updatedAt),
            default => $isToday
                ? new Card(CardTag::Booked, PassengerCardReason::Today, 2, null, CardPriority::TODAY, $updatedAt)
                : new Card(CardTag::Booked, PassengerCardReason::Booked, 1, null, CardPriority::BOOKED, $updatedAt),
        };
    }
}
