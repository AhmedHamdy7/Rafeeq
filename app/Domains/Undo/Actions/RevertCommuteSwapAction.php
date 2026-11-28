<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Booking\Enums\CommuteSwapStatus;
use App\Domains\Booking\Models\CommuteSwap;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Support\UserState;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;

final readonly class RevertCommuteSwapAction implements RevertsAction
{
    public function revert(UndoToken $token): void
    {
        $swap = CommuteSwap::query()->whereKey($token->payload_json['swapId'] ?? null)->lockForUpdate()->first();

        if ($swap === null || $swap->status !== CommuteSwapStatus::Scheduled) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        $swap->forceFill(['status' => CommuteSwapStatus::Undone->value])->save();

        UserState::bump([
            (string) $swap->out_user_id,
            (string) SeatRequest::query()->whereKey($swap->in_seat_request_id)->value('passenger_user_id'),
            (string) $token->user_id,
        ]);
    }
}
