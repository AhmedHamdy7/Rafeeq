<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Support\UserState;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;

final readonly class RevertSeatRequestCounterofferAction implements RevertsAction
{
    private const array CLEARED = [
        'counteroffered_at', 'counteroffered_by', 'counteroffer_note', 'counteroffer_answered_at',
        'counteroffer_pickup_point', 'counteroffer_pickup_lat', 'counteroffer_pickup_lng', 'counteroffer_pickup_label',
        'counteroffer_dropoff_point', 'counteroffer_dropoff_lat', 'counteroffer_dropoff_lng', 'counteroffer_dropoff_label',
        'counteroffer_pickup_google_place_id', 'counteroffer_pickup_area_id',
        'counteroffer_dropoff_google_place_id', 'counteroffer_dropoff_area_id',
    ];

    public function revert(UndoToken $token): void
    {
        $legs = $token->payload_json['legs'] ?? [];
        $requests = SeatRequest::query()->whereKey(array_column($legs, 'seatRequestId'))->lockForUpdate()->get()->keyBy('id');

        foreach ($legs as $leg) {
            if ($requests->get($leg['seatRequestId'])?->status !== SeatRequestStatus::Counteroffered) {
                throw DomainException::of(ErrorCode::UndoExpired);
            }
        }

        $users = [(string) $token->user_id];

        foreach ($legs as $leg) {
            $request = $requests->get($leg['seatRequestId']);

            $request->forceFill([
                ...array_fill_keys(self::CLEARED, null),
                'counteroffer_allow_keep' => false,
                'status' => SeatRequestStatus::Pending->value,
                'expires_at' => $leg['expiresAt'],
                'responded_by' => $leg['respondedBy'],
                'responded_at' => $leg['respondedAt'],
            ])->save();

            $users[] = (string) $request->passenger_user_id;
        }

        UserState::bump(array_values(array_unique($users)));
    }
}
