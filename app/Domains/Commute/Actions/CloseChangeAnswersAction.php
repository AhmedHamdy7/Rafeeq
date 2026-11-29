<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Support\ChangeSettings;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class CloseChangeAnswersAction
{
    public function remind(): int
    {
        $sent = 0;

        foreach ($this->dueIds(fn (Builder $query) => $query
            ->whereNull('reminded_at')
            ->where('answer_by', '>', now())
            ->where('answer_by', '<=', now()->addHours(ChangeSettings::reminderHours()))) as $id) {
            $sent += DB::transaction(function () use ($id): int {
                $row = $this->claim($id, fn (Builder $query) => $query->whereNull('reminded_at')->where('answer_by', '>', now()));

                if ($row === null) {
                    return 0;
                }

                $row->forceFill(['reminded_at' => now()])->save();

                if ($row->passenger !== null) {
                    Notifier::send($row->passenger, NotificationType::TimeChangeReminder, [
                        'name' => $this->driverName($row->changeProposal),
                    ], [
                        'changeProposalId' => (string) $row->change_proposal_id,
                        'answerBy' => $row->answer_by->toIso8601String(),
                    ], dedupeKey: "time_change_reminder:{$row->getKey()}");
                }

                return 1;
            });
        }

        return $sent;
    }

    public function close(?string $proposalId = null, bool $now = false): int
    {
        $closed = 0;
        $due = fn (Builder $query) => $query
            ->when(! $now, fn (Builder $query) => $query->where('answer_by', '<=', now()))
            ->when($proposalId !== null, fn (Builder $query) => $query->where('change_proposal_id', $proposalId));

        foreach ($this->dueIds($due) as $id) {
            $closed += DB::transaction(function () use ($id, $due): int {
                $row = $this->claim($id, $due);

                if ($row === null) {
                    return 0;
                }

                $row->forceFill([
                    'response' => ChangeRiderResponse::Leave->value,
                    'closed_at' => now(),
                ])->save();

                if ($row->passenger !== null) {
                    Notifier::send($row->passenger, NotificationType::TimeChangeLeft, [
                        'name' => $this->driverName($row->changeProposal),
                        'date' => $row->changeProposal->effective_from->toDateString(),
                    ], [
                        'changeProposalId' => (string) $row->change_proposal_id,
                        'commuteId' => (string) $row->changeProposal->commute_offer_id,
                        'lastRideDate' => (string) $row->last_ride_date?->toDateString(),
                    ], dedupeKey: "time_change_left:{$row->getKey()}");
                }

                CardChanges::of((string) $row->passenger_user_id, CardKind::ChangeProposal, (string) $row->change_proposal_id)
                    ->add((string) $row->changeProposal->commuteOffer?->driver_profile_id, CardKind::ChangeProposal, (string) $row->change_proposal_id)
                    ->flush();

                return 1;
            });
        }

        return $closed;
    }

    /**
     * @param  callable(Builder<ChangeProposalRider>): mixed  $filter
     * @return list<string>
     */
    private function dueIds(callable $filter): array
    {
        $query = ChangeProposalRider::query()
            ->where('response', ChangeRiderResponse::None->value)
            ->whereNull('closed_at')
            ->whereIn('change_proposal_id', ChangeProposal::query()->where('status', ChangeProposalStatus::Pending->value)->select('id'))
            ->orderBy('answer_by')
            ->orderBy('id');

        $filter($query);

        return $query->pluck('id')->map(fn ($id): string => (string) $id)->all();
    }

    /**
     * @param  callable(Builder<ChangeProposalRider>): mixed  $filter
     */
    private function claim(string $id, callable $filter): ?ChangeProposalRider
    {
        $query = ChangeProposalRider::query()
            ->whereKey($id)
            ->where('response', ChangeRiderResponse::None->value)
            ->whereNull('closed_at')
            ->lock('for update skip locked');

        $filter($query);

        $row = $query->first();

        if ($row === null) {
            return null;
        }

        $row->load(['passenger', 'changeProposal.commuteOffer']);

        return $row->changeProposal->status->isLive() ? $row : null;
    }

    private function driverName(ChangeProposal $proposal): string
    {
        return (string) User::query()->whereKey($proposal->commuteOffer?->driver_profile_id)->value('public_first_name');
    }
}
