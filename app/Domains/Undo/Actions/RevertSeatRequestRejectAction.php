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
        $legs = $token->payload_json['legs'] ?? [];
        $requests = SeatRequest::query()->whereKey(array_column($legs, 'seatRequestId'))->lockForUpdate()->get()->keyBy('id');
        $users = [(string) $token->user_id];

        foreach ($legs as $leg) {
            $request = $requests->get($leg['seatRequestId'] ?? null);

            if ($request === null || $request->status !== SeatRequestStatus::Rejected) {
                throw DomainException::of(ErrorCode::UndoExpired);
            }
        }

        foreach ($legs as $leg) {
            $request = $requests->get($leg['seatRequestId']);
            $previous = SeatRequestStatus::from((string) $leg['previousStatus']);

            $request->forceFill([
                'status' => $previous->value,
                'waitlist_position' => $leg['previousWaitlistPosition'] ?? null,
                'responded_by' => $leg['previousRespondedBy'] ?? null,
                'responded_at' => $leg['previousRespondedAt'] ?? null,
                'response_note' => $leg['previousResponseNote'] ?? null,
                'decline_reason_code' => null,
                'decline_note' => null,
                'ended_at' => null,
            ])->save();

            if ($previous === SeatRequestStatus::Waitlisted) {
                WaitlistPositions::renumber($request->commute_offer_id);
            }

            $users[] = (string) $request->passenger_user_id;
        }

        UserState::bump(array_values(array_unique($users)));
    }
}
