<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;

final readonly class RevertCommuteDeleteAction implements RevertsAction
{
    public function revert(UndoToken $token): void
    {
        $previous = $token->payload_json['previous'] ?? [];

        $offers = CommuteOffer::query()->whereKey(array_keys($previous))->orderBy('id')->lockForUpdate()->get();

        if ($offers->count() !== count($previous) || $offers->contains(fn (CommuteOffer $offer): bool => $offer->status !== CommuteOfferStatus::Archived)) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        foreach ($offers as $offer) {
            $offer->forceFill([
                'status' => CommuteOfferStatus::from((string) $previous[(string) $offer->getKey()])->value,
                'archived_at' => null,
            ])->save();
        }

        UserState::bump([(string) $token->user_id]);
    }
}
