<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\WaitlistPositions;
use App\Domains\Card\Support\UserState;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;

final readonly class RevertSeatRequestRejectAction implements RevertsAction
{
    public function revert(UndoToken $token): void
    {
        $payload = $token->payload_json;

        $request = SeatRequest::query()->whereKey($payload['seatRequestId'] ?? null)->lockForUpdate()->first();

        if ($request === null || $request->status !== SeatRequestStatus::Rejected) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        $previous = SeatRequestStatus::from((string) $payload['previousStatus']);

        $request->forceFill([
            'status' => $previous->value,
            'waitlist_position' => $payload['previousWaitlistPosition'] ?? null,
            'responded_by' => $payload['previousRespondedBy'] ?? null,
            'responded_at' => $payload['previousRespondedAt'] ?? null,
            'response_note' => $payload['previousResponseNote'] ?? null,
        ])->save();

        if ($previous === SeatRequestStatus::Waitlisted) {
            WaitlistPositions::renumber($request->commute_offer_id);
        }

        UserState::bump([(string) $request->passenger_user_id, (string) $token->user_id]);
    }
}
