<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use Carbon\CarbonInterface;

final class ChangeProposalCardState
{
    public static function forPassenger(ChangeProposalStatus $status, ChangeRiderResponse $herResponse = ChangeRiderResponse::None, ?CarbonInterface $updatedAt = null): Card
    {
        return match (true) {
            $status === ChangeProposalStatus::Pending && $herResponse === ChangeRiderResponse::None => new Card(CardTag::NeedsYou, PassengerCardReason::TimeChange, 1, CardStep::YourAnswer, CardPriority::NEEDS_YOU, $updatedAt),
            $status === ChangeProposalStatus::Pending && $herResponse === ChangeRiderResponse::Keep => new Card(CardTag::Waiting, PassengerCardReason::TimeChange, 1, CardStep::YourSeat, CardPriority::WAITING, $updatedAt),
            $status === ChangeProposalStatus::Pending => new Card(CardTag::Waiting, PassengerCardReason::TimeChange, 1, CardStep::Ends, CardPriority::WAITING, $updatedAt),
            $status === ChangeProposalStatus::Applied && $herResponse === ChangeRiderResponse::Keep => new Card(CardTag::Booked, PassengerCardReason::TimeChange, 1, CardStep::YourSeat, CardPriority::BOOKED, $updatedAt),
            default => new Card(CardTag::Done, PassengerCardReason::TimeChange, 1, CardStep::Closed, CardPriority::DONE, $updatedAt),
        };
    }
}
