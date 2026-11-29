<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

final readonly class RespondToChangeProposalAction
{
    public function respond(ChangeProposalRider $rider, ChangeRiderResponse $response): ChangeProposalRider
    {
        return DB::transaction(function () use ($rider, $response): ChangeProposalRider {
            $row = ChangeProposalRider::query()->whereKey($rider->getKey())->lockForUpdate()->firstOrFail();
            $proposal = ChangeProposal::query()->whereKey($row->change_proposal_id)->with('commuteOffer')->firstOrFail();

            if (! $proposal->status->isLive() || $row->answer_by->isPast() || $row->closed_at !== null) {
                throw DomainException::of(ErrorCode::ChangeProposalNotLive, fields: [
                    'status' => [strtoupper($proposal->status->value)],
                    'answerBy' => [$row->answer_by->toIso8601String()],
                ]);
            }

            if (! $row->response->canTransitionTo($response)) {
                throw DomainException::of(ErrorCode::ValidationFailed, fields: ['response' => [$response->value]]);
            }

            if ($row->response === $response) {
                return $row;
            }

            $row->forceFill([
                'response' => $response->value,
                'responded_at' => now(),
                'answer_count' => $row->answer_count + 1,
            ])->save();

            $driver = User::query()->find($proposal->commuteOffer?->driver_profile_id);
            $passenger = User::query()->find($row->passenger_user_id);

            if ($driver !== null) {
                Notifier::send($driver, NotificationType::TimeChangeAnswered, [
                    'name' => (string) $passenger?->public_first_name,
                ], [
                    'changeProposalId' => (string) $proposal->getKey(),
                    'commuteId' => (string) $proposal->commute_offer_id,
                    'response' => $response->value,
                ], wording: 'time_change_answered_'.$response->value,
                    dedupeKey: "time_change_answered:{$row->getKey()}:{$row->answer_count}");
            }

            CardChanges::of((string) $row->passenger_user_id, CardKind::ChangeProposal, (string) $proposal->getKey())
                ->add((string) $driver?->getKey(), CardKind::ChangeProposal, (string) $proposal->getKey())
                ->flush();

            return $row;
        });
    }
}
