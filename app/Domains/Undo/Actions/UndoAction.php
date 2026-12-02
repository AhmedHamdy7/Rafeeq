<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Models\UndoToken;
use Illuminate\Support\Facades\DB;

final readonly class UndoAction
{
    public function execute(User $user, string $token): UndoToken
    {
        return DB::transaction(function () use ($user, $token): UndoToken {
            $undo = UndoToken::query()
                ->where('token', $token)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($undo === null) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            if (! $undo->isOpen()) {
                throw DomainException::of(ErrorCode::UndoExpired);
            }

            $ids = $undo->outboxEventIds();

            if ($ids !== [] && OutboxEvent::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id', 'published_at'])->contains(fn (OutboxEvent $event): bool => $event->published_at !== null)) {
                throw DomainException::of(ErrorCode::UndoExpired);
            }

            app($undo->action->reverter())->revert($undo);

            if ($ids !== []) {
                OutboxEvent::query()->whereKey($ids)->whereNull('published_at')->delete();
            }

            $undo->forceFill(['undone_at' => now()])->save();

            return $undo;
        });
    }
}
