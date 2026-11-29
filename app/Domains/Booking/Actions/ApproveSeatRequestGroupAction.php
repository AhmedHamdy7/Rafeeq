<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\AutoBookSuggestion;
use App\Domains\Booking\Support\RequestGroup;
use App\Domains\Booking\Support\SeatGroupApproval;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class ApproveSeatRequestGroupAction
{
    public function __construct(
        private ApproveSeatRequestAction $approve,
        private RespondToSeatRequestAction $respond,
    ) {}

    /**
     * @return array{0: SeatGroupApproval, 1: UndoToken}
     */
    public function execute(SeatRequest $request, User $approver): array
    {
        return DB::transaction(fn (): array => Undo::run($approver, UndoableAction::SeatRequestApprove, function () use ($request, $approver): array {
            $since = CarbonImmutable::now()->subSecond();
            $before = $this->snapshot(RequestGroup::legs($request)->all());
            $approval = $this->approveLegs($request, $approver);
            AutoBookSuggestion::noteAccept($approval->first()->request);
            $bookingIds = [];

            foreach ($approval->approvals as $leg) {
                foreach ($leg->bookings as $booking) {
                    $bookingIds[] = (string) $booking->id;
                }
            }

            return [$approval, ['since' => $since->toIso8601String(), 'legs' => $before, 'bookingIds' => $bookingIds]];
        }));
    }

    public function approveLegs(SeatRequest $request, User $approver, bool $driverDecides = true): SeatGroupApproval
    {
        return DB::transaction(function () use ($request, $approver, $driverDecides): SeatGroupApproval {
            $approvals = [];
            $waitlisted = [];

            foreach (RequestGroup::legs($request) as $index => $leg) {
                try {
                    $approvals[] = $this->approve->execute(SeatRequest::query()->findOrFail($leg->id), $approver, $driverDecides);
                } catch (DomainException $refused) {
                    if ($index === 0 || $refused->errorCode !== ErrorCode::SeatUnavailable) {
                        throw $refused;
                    }

                    $waitlisted[] = $this->respond->waitlist(SeatRequest::query()->findOrFail($leg->id), $approver);
                }
            }

            return new SeatGroupApproval($approvals, $waitlisted);
        });
    }

    /**
     * @param  list<SeatRequest>  $legs
     * @return list<array<string, mixed>>
     */
    private function snapshot(array $legs): array
    {
        $snapshot = [];

        foreach ($legs as $leg) {
            $group = CommuteGroup::query()->where('commute_offer_id', $leg->commute_offer_id)->first();
            $member = $group === null ? null : GroupMember::query()
                ->where('commute_group_id', $group->id)
                ->where('user_id', $leg->passenger_user_id)
                ->first();

            $snapshot[] = [
                'seatRequestId' => (string) $leg->id,
                'status' => $leg->status->value,
                'respondedBy' => $leg->responded_by,
                'respondedAt' => $leg->responded_at?->toIso8601String(),
                'waitingWeekdays' => array_map(fn (Weekday $day): string => $day->value, WaitingList::weekdays($leg)),
                'groupExisted' => $group !== null,
                'member' => $member?->only(['id', 'role', 'status', 'committed_days_mask', 'left_at', 'notice_given_at']),
            ];
        }

        return $snapshot;
    }
}
