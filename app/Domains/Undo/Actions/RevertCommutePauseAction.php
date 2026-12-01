<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Actions\ResumeCommuteAction;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;

/**
 * Undo of a scheduled pause: intake back to OPEN, `pausedFrom` cleared, the pause fee voided and the
 * reliability mark reversed. The riders' notices were still held in the undo window, so they are
 * dropped rather than followed by a "back on" notice.
 */
final readonly class RevertCommutePauseAction implements RevertsAction
{
    public function __construct(private ResumeCommuteAction $resume) {}

    public function revert(UndoToken $token): void
    {
        $offer = CommuteOffer::query()->whereKey($token->payload_json['commuteId'] ?? null)->lockForUpdate()->first();

        if ($offer === null || $offer->intake !== CommuteIntake::PausedForPause || $offer->operation !== CommuteOperation::Running) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        $this->resume->undoPause($offer);

        UserState::bump([(string) $token->user_id]);
    }
}
