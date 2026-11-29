<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Support\ChangeImpact;
use App\Domains\Commute\Support\ChangeTerms;
use App\Domains\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class RemindAndCloseChangeProposalsAction
{
    public function __construct(
        private ChangeImpact $impact,
        private ProposeCommuteChangeAction $propose,
        private CloseChangeAnswersAction $answers,
        private ApplyChangeProposalAction $apply,
    ) {}

    /**
     * @return array{asked: int, reminded: int, closed: int, applied: int}
     */
    public function execute(): array
    {
        return [
            'asked' => $this->askLateJoiners(),
            'reminded' => $this->answers->remind(),
            'closed' => $this->answers->close(),
            'applied' => $this->apply->due(),
        ];
    }

    public function askLateJoiners(): int
    {
        $asked = 0;

        $ids = ChangeProposal::query()
            ->where('status', ChangeProposalStatus::Pending->value)
            ->where('effective_from', '>', CarbonImmutable::now('Africa/Cairo')->toDateString())
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $asked += DB::transaction(function () use ($id): int {
                $proposal = ChangeProposal::query()->whereKey($id)->lock('for update skip locked')->first();

                if ($proposal === null || ! $proposal->status->isLive()) {
                    return 0;
                }

                $known = $proposal->riders()->pluck('passenger_user_id')->map(fn ($userId): string => (string) $userId)->all();
                $driver = User::query()->find($proposal->commuteOffer?->driver_profile_id);
                $changes = new CardChanges;
                $added = 0;

                foreach ($this->impact->riders(ChangeTerms::fromProposal($proposal)) as $rider) {
                    if ($rider['answerBy'] === null || in_array($rider['userId'], $known, true)) {
                        continue;
                    }

                    $row = $this->propose->addRider($proposal, $rider);
                    ProposeCommuteChangeAction::tellReceived($row, $driver);
                    $changes->add($rider['userId'], CardKind::ChangeProposal, (string) $proposal->getKey());
                    $added++;
                }

                $changes->flush();

                return $added;
            });
        }

        return $asked;
    }
}
