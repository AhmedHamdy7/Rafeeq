<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Booking\Enums\DeclineReason;
use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\RequestGroup;
use App\Domains\Booking\Support\RideAlternatives;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Booking\Support\WaitlistPositions;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Illuminate\Support\Facades\DB;

/**
 * The answers to a seat request that are not an approval: a refusal by the driver,
 * a withdrawal by the passenger, and the two sweeps that close requests which can no
 * longer be answered — a during-ride request past its three minutes, and a one-day
 * request whose day has gone by.
 *
 * 🔴 Nothing else closes a request (Feature 03 R-4, BOOK-36, decision C2-note). It stays
 * until the driver accepts or rejects it, she withdraws it, or its day passes. Waiting-
 * list places never expire either.
 *
 * Approval lives in its own Action because it is the one that touches seats under
 * a lock. These three change only the request itself.
 */
final readonly class RespondToSeatRequestAction
{
    /**
     * @return array{0: SeatRequest, 1: UndoToken}
     */
    public function reject(SeatRequest $request, User $driver, DeclineReason $reason, ?string $note = null): array
    {
        $legs = RequestGroup::legs($request);

        foreach ($legs as $leg) {
            $this->assertOpen($leg);
        }

        return DB::transaction(fn (): array => Undo::run($driver, UndoableAction::SeatRequestReject, function () use ($legs, $driver, $reason, $note): array {
            $previous = [];
            $changes = new CardChanges;

            foreach ($legs as $leg) {
                $previous[] = [
                    'seatRequestId' => (string) $leg->id,
                    'previousStatus' => $leg->status->value,
                    'previousWaitlistPosition' => $leg->waitlist_position,
                    'previousRespondedBy' => $leg->responded_by,
                    'previousRespondedAt' => $leg->responded_at?->toIso8601String(),
                    'previousResponseNote' => $leg->response_note,
                ];

                $wasWaiting = $leg->status === SeatRequestStatus::Waitlisted;

                $leg->forceFill([
                    'status' => SeatRequestStatus::Rejected->value,
                    'waitlist_position' => null,
                    'responded_by' => $driver->id,
                    'responded_at' => now(),
                    'response_note' => null,
                    'decline_reason_code' => $reason->value,
                    'decline_note' => $note,
                ])->save();

                $this->closeTheirPlaceInTheQueue($leg, $wasWaiting);

                $changes->add((string) $leg->passenger_user_id, CardKind::SeatRequest, (string) $leg->id)
                    ->add((string) $driver->id, CardKind::SeatRequest, (string) $leg->id);
            }

            $first = $legs->first();
            $alternatives = RideAlternatives::forRequest($first);

            Notifier::send($first->passenger, NotificationType::SeatDeclined,
                ['name' => $driver->public_first_name],
                [
                    'seatRequestId' => (string) $first->id,
                    ...($first->request_group_id === null ? [] : ['requestGroupId' => $first->request_group_id]),
                    'reasonCode' => $reason->value,
                    'alternativesCount' => $alternatives['count'],
                    'alternativesAroundLocal' => $alternatives['aroundLocal'],
                ],
                dedupeKey: 'seat_declined:'.RequestGroup::key($first).':'.$first->responded_at?->getTimestamp(),
            );

            $changes->flush();

            return [$first, ['legs' => $previous]];
        }));
    }

    /**
     * "Waitlist" — the driver's third answer, and screen 28's third button.
     *
     * Not a yes and not a no: "I would take you, but not this week." A driver whose car is
     * full today should be able to keep somebody rather than refuse them, and refusing was
     * the only option this Action offered — so the passenger's alternative was to be
     * declined and have to ask again, on a commute they had already been judged suitable
     * for.
     *
     * 🔴 Also how a waiting-list application is approved (Feature 03 R-1, BOOK-18): she asked
     * to join his list — because the day was full, or because she already rides with somebody
     * else at that time — and this is his yes. Nothing joins a waiting list without it. It
     * works on a seat request too, even on a day with a free seat: that is the driver choosing.
     */
    public function waitlist(SeatRequest $request, User $driver, ?string $note = null): SeatRequest
    {
        if ($request->status !== SeatRequestStatus::Pending) {
            // Only a pending request can be parked. One already waiting has nowhere to go,
            // and an answered one is not a conversation any more.
            throw DomainException::of(ErrorCode::SeatRequestNotPending);
        }

        CommuteGuards::assertCommuteNotPaused($request->commute_offer_id);

        return DB::transaction(function () use ($request, $driver, $note): SeatRequest {
            /*
             * The position is taken here rather than left null: the queue's order is what
             * the passenger is shown ("you are second in line"), and a member of it with
             * no place in it would sort unpredictably against the ones that have.
             */
            $position = $this->waitlistPositionFor($request);

            $request->forceFill([
                'status' => SeatRequestStatus::Waitlisted->value,
                'waitlist_position' => $position,
                'responded_by' => $driver->id,
                'responded_at' => now(),
                'response_note' => $note,
                /*
                 * A waiting-list place never expires (Feature 03 R-4): it lasts until a seat
                 * goes to her, she leaves, or the driver removes her.
                 */
                'expires_at' => null,
            ])->save();

            CardChanges::of((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->id)
                ->add((string) $driver->id, CardKind::SeatRequest, (string) $request->id)
                ->flush();

            return $request;
        });
    }

    /**
     * The back of the queue, taken from the highest place in use rather than from how many
     * are waiting — see {@see RequestSeatAction::nextWaitlistPosition()} for why a count
     * hands out a position somebody is already standing in.
     */
    private function waitlistPositionFor(SeatRequest $request): int
    {
        $waiting = SeatRequest::query()
            ->where('commute_offer_id', $request->commute_offer_id)
            ->where('status', SeatRequestStatus::Waitlisted->value);

        // An admin setting (Feature 03 R-1 follow-up): 10 unless operations decide otherwise.
        $cap = (int) PlatformSetting::value('booking.max_waitlist_size', config('rafeeq.booking.max_waitlist_size'));

        if ($cap > 0 && $waiting->clone()->count() >= $cap) {
            throw DomainException::of(ErrorCode::WaitlistFull);
        }

        return (int) $waiting->max('waitlist_position') + 1;
    }

    /**
     * The passenger changing their mind before an answer. Withdrawn rather than
     * rejected, so a driver's refusal rate is not inflated by requests they never
     * saw.
     */
    public function withdraw(SeatRequest $request): SeatRequest
    {
        if (! $request->status->isOpen()) {
            throw DomainException::of(ErrorCode::SeatRequestNotPending);
        }

        $legs = RequestGroup::legs($request);
        $changes = new CardChanges;

        DB::transaction(function () use ($legs, $changes): void {
            foreach ($legs as $leg) {
                if (! in_array($leg->status, [SeatRequestStatus::Pending, SeatRequestStatus::Waitlisted, SeatRequestStatus::Counteroffered], true)) {
                    continue;
                }

                $wasWaiting = $leg->status === SeatRequestStatus::Waitlisted;

                $leg->forceFill([
                    'status' => SeatRequestStatus::Withdrawn->value,
                    'waitlist_position' => null,
                    'responded_at' => now(),
                ])->save();

                $this->closeTheirPlaceInTheQueue($leg, $wasWaiting);

                SeatOfferClosure::closeForRequest((string) $leg->getKey(), SeatOfferClosedReason::RequestWithdrawn);

                $changes->add((string) $leg->passenger_user_id, CardKind::SeatRequest, (string) $leg->id)
                    ->add((string) $leg->commuteOffer?->driver_profile_id, CardKind::SeatRequest, (string) $leg->id);
            }

            $changes->flush();
        });

        return $request->refresh();
    }

    /**
     * One-day requests whose day has gone by (Feature 03 R-4: "a one-day request whose date has
     * passed closes").
     *
     * 🔴 Needed now that requests do not expire: a trial for last Tuesday is not a question
     * anybody can answer, and left open it would hold her one open request on that commute.
     * Closed `closed_date_passed`, not `expired` — nobody failed to answer in time; the day simply
     * passed, and `expired` would read as a mark against the driver.
     *
     * One-day means a `trial`, or a waiting-list place pinned to one date (a single-date switch
     * puts her back on the old list for that morning only). A recurring request that happens to
     * name a first day is about a pattern, and stays.
     *
     * "Passed" is the commute's own calendar: the day before today in Cairo, where every
     * commute's days are written — a 07:00 run is not "yesterday" at 01:00 UTC on the same date.
     *
     * @return int how many closed
     */
    public static function closeDatePassed(): int
    {
        $today = now('Africa/Cairo')->toDateString();

        $ids = SeatRequest::query()
            ->whereIn('status', [
                SeatRequestStatus::Pending->value,
                SeatRequestStatus::Waitlisted->value,
                SeatRequestStatus::Counteroffered->value,
            ])
            ->whereNotNull('scheduled_trip_id')
            ->where(fn ($query) => $query
                ->where('commitment', SeatRequestCommitment::OneRide->value)
                ->orWhere('status', SeatRequestStatus::Waitlisted->value))
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->where('trip_date', '<', $today)
                ->select('id'))
            ->orderBy('id')
            ->pluck('id');

        return self::closeAsDatePassed($ids->map(fn ($id): string => (string) $id)->all());
    }

    public static function closeAsDatePassed(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $offers = SeatRequest::query()
            ->whereIn('id', $ids)
            ->where('status', SeatRequestStatus::Waitlisted->value)
            ->distinct()
            ->pluck('commute_offer_id');

        $closed = SeatRequest::query()
            ->whereIn('id', $ids)
            ->update([
                'status' => SeatRequestStatus::ClosedDatePassed->value,
                'waitlist_position' => null,
            ]);

        // The places behind them move up, so nobody reads "third in line" when she is second.
        foreach ($offers as $offerId) {
            WaitlistPositions::renumber((string) $offerId);
        }

        return $closed;
    }

    /**
     * Somebody leaving the middle of the queue would otherwise leave a hole in it,
     * and everybody behind them would be told they are further back than they are —
     * "you are third in line" when they are second.
     *
     * Only when they were actually waiting: renumbering on every refusal would be a
     * query per answered request for nothing.
     */
    private function closeTheirPlaceInTheQueue(SeatRequest $request, bool $wasWaiting): void
    {
        if ($wasWaiting) {
            WaitlistPositions::renumber($request->commute_offer_id);
        }
    }

    private function assertOpen(SeatRequest $request): void
    {
        if ($request->status !== SeatRequestStatus::Pending
            && $request->status !== SeatRequestStatus::Waitlisted) {
            throw DomainException::of(ErrorCode::SeatRequestNotPending);
        }
    }
}
