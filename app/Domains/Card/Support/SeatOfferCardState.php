<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use Carbon\CarbonInterface;

final class SeatOfferCardState
{
    public static function forPassenger(SeatOfferStatus $status, ?SeatOfferSource $source = null, ?CarbonInterface $updatedAt = null): Card
    {
        $reason = $source === SeatOfferSource::DriverResume ? PassengerCardReason::SeatBackOffered : PassengerCardReason::SeatOffered;

        return match ($status) {
            SeatOfferStatus::Open => new Card(CardTag::NeedsYou, $reason, 0, CardStep::SeatOpened, CardPriority::NEEDS_YOU, $updatedAt),
            SeatOfferStatus::Accepted => new Card(CardTag::Booked, PassengerCardReason::Booked, 1, null, CardPriority::BOOKED, $updatedAt),
            SeatOfferStatus::Declined, SeatOfferStatus::Withdrawn => new Card(CardTag::Done, $reason, 0, CardStep::Closed, CardPriority::DONE, $updatedAt),
            SeatOfferStatus::TakenByOther, SeatOfferStatus::Ineligible, SeatOfferStatus::Closed => new Card(CardTag::Done, $reason, 0, CardStep::Closed, CardPriority::ANSWER, $updatedAt),
        };
    }

    public static function forDriver(SeatOfferStatus $status, ?CarbonInterface $updatedAt = null): Card
    {
        return match ($status) {
            SeatOfferStatus::Open => new Card(CardTag::Waiting, DriverCardReason::WaitlistOffered, 0, CardStep::SeatOpened, CardPriority::forDriver(DriverCardReason::WaitlistOffered), $updatedAt),
            SeatOfferStatus::Accepted => new Card(CardTag::Booked, DriverCardReason::RiderBooked, 1, null, CardPriority::forDriver(DriverCardReason::RiderBooked), $updatedAt),
            default => new Card(CardTag::Done, DriverCardReason::WaitlistOffered, 0, CardStep::Closed, CardPriority::DONE, $updatedAt),
        };
    }
}
