<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Support\UserState;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;
use Carbon\CarbonImmutable;

final readonly class RevertWaitlistRemoveAction implements RevertsAction
{
    public function revert(UndoToken $token): void
    {
        $payload = $token->payload_json;
        $previous = SeatRequestStatus::from((string) ($payload['previousStatus'] ?? ''));

        $request = SeatRequest::query()->whereKey($payload['seatRequestId'] ?? null)->lockForUpdate()->first();

        $expected = $previous === SeatRequestStatus::Waitlisted ? SeatRequestStatus::Rejected : $previous;

        if ($request === null
            || $request->status !== $expected
            || WaitlistEntry::query()->where('seat_request_id', $request->getKey())->exists()) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        $request->forceFill([
            'status' => $previous->value,
            'responded_at' => $payload['previousRespondedAt'] ?? null,
        ])->save();

        foreach ((array) ($payload['entries'] ?? []) as $entry) {
            WaitingList::join($request, [Weekday::from((string) $entry['weekday'])], CarbonImmutable::parse((string) $entry['joinedAt']));
        }

        SeatOffer::query()
            ->whereIn('id', (array) ($payload['offerIds'] ?? []))
            ->where('status', SeatOfferStatus::Withdrawn->value)
            ->update(['status' => SeatOfferStatus::Open->value, 'closed_at' => null, 'closed_reason' => null]);

        UserState::bump([(string) $request->passenger_user_id, (string) $token->user_id]);
    }
}
