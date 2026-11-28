<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Commute\Enums\ChangeApprovalResponse;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use Carbon\CarbonInterface;

final class ChangeProposalCardState
{
    public static function forPassenger(ChangeProposalStatus $status, ?ChangeApprovalResponse $herResponse = null, ?CarbonInterface $updatedAt = null): Card
    {
        return match ($status) {
            ChangeProposalStatus::Pending => $herResponse === null
                ? new Card(CardTag::NeedsYou, PassengerCardReason::TimeChange, 1, CardStep::YourAnswer, CardPriority::NEEDS_YOU, $updatedAt)
                : new Card(CardTag::Waiting, PassengerCardReason::TimeChange, 1, CardStep::Ends, CardPriority::WAITING, $updatedAt),
            ChangeProposalStatus::Applied => new Card(CardTag::Booked, PassengerCardReason::TimeChange, 1, CardStep::YourSeat, CardPriority::BOOKED, $updatedAt),
            ChangeProposalStatus::Rejected, ChangeProposalStatus::Withdrawn, ChangeProposalStatus::Expired => new Card(CardTag::Done, PassengerCardReason::TimeChange, 1, CardStep::Closed, CardPriority::DONE, $updatedAt),
        };
    }
}
