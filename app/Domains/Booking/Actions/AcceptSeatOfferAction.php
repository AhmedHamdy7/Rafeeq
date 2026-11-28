<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\BookingActorType;
use App\Domains\Booking\Enums\BookingEventType;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Enums\SwitchReason;
use App\Domains\Booking\Enums\SwitchScope;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\BookingEventLog;
use App\Domains\Booking\Support\ReplacementRule;
use App\Domains\Booking\Support\RequestKinds;
use App\Domains\Booking\Support\SameTimeBookings;
use App\Domains\Booking\Support\SeatAcceptance;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Booking\Support\WaitlistEligibility;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\ScheduleLock;
use App\Domains\Group\Actions\AddMemberToGroupAction;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Support\Outbox;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Payment\Support\PassengerDebt;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * A waiting passenger takes the seat she was offered (Feature 03 v3: "**first eligible
 * server-committed acceptance wins**, no 5-minute timer or driver manual selection").
 *
 * 🔴 v3 is explicit that the winner is decided by SERVER TRANSACTION ORDER, and that the user's
 * acceptance of "first accept" does **not** authorise first-device-tap priority. Those are
 * different things: whose request arrives first depends on her phone, her signal and how far she is
 * from the data centre, none of which is a fair basis for giving away a seat. So the race is
 * resolved exactly where seat approval already resolves it — a row lock on the trip — and never by
 * a timestamp the client sent.
 *
 * The lock order and the reasoning mirror `ApproveSeatRequestAction`, deliberately: two code paths
 * that both allocate the same seats must take the same lock in the same order, or they deadlock
 * instead of queueing.
 */
final readonly class AcceptSeatOfferAction
{
    public function __construct(
        private CreateBookingAction $createBooking,
        private AddMemberToGroupAction $addMember,
        private OfferSeatToWaitlistAction $offerSeat,
        private BuildNavigationItineraryAction $itinerary,
        private CancelBookingAction $cancelBooking,
    ) {}

    /**
     * @param  Booking|null  $switchFrom  a confirmed booking she is leaving in the same breath
     * @param  bool  $joinOldWaitlist  re-add her to the OLD commute's waiting list
     * @param  SwitchScope  $scope  whether the switch moves this morning only or every future day
     *                              she holds on the old commute — see {@see SwitchScope}
     */
    public function execute(
        SeatOffer $offer,
        ?Booking $switchFrom = null,
        SwitchReason $reason = SwitchReason::Voluntary,
        bool $joinOldWaitlist = false,
        SwitchScope $scope = SwitchScope::ThisDate,
    ): SeatAcceptance {
        /*
         * 🔴 The 12-hour lock, before the transaction opens (Feature 03 v5: "New bookings after
         * lock only when compatible with frozen commitments").
         *
         * A seat freed by somebody cancelling the night before is exactly the case this guards: the
         * day is frozen, the remaining riders have planned their mornings around its arrival, and
         * whoever takes the empty seat must not make them late. Checked here rather than inside the
         * lock because it composes the itinerary — one routing call per leg — and the whole point of
         * the lock below is to be held briefly. {@see ScheduleLock} documents the race that buys.
         */
        $this->assertKeepsTheFrozenPromise($offer);

        // PAY-46: suspended for debt, she may not take a seat until she pays.
        $offer->loadMissing('seatRequest');
        PassengerDebt::assertMayBook($offer->seatRequest->passenger_user_id);

        /*
         * The other days she is giving up, worked out BEFORE the transaction so they can be locked
         * with everything else in one sorted pass. Empty unless this is a recurring-scope switch.
         */
        $alsoReleasing = $switchFrom === null || ! $scope->reachesFutureDays()
            ? collect()
            : $this->herOtherFutureDays($switchFrom);

        return DB::transaction(function () use (
            $offer, $switchFrom, $reason, $joinOldWaitlist, $scope, $alsoReleasing
        ): SeatAcceptance {
            /*
             * 1. Lock the trip — and the one she is leaving, if this is a switch, and every other
             *    day a recurring-scope switch gives up.
             *
             * 🔴 Locked in SORTED ID ORDER, always. This is the detail that cannot be got wrong by
             * a later edit: two passengers switching in opposite directions between the same pair
             * of days would, with naive ordering, each hold the lock the other needs. Sorting the
             * ids means they queue instead. The second acceptance of either seat waits here rather
             * than reading a stale `seats_taken` and passing the same check.
             *
             * 🔴 And the recurring days join the SAME sorted set rather than being locked later as
             * they are released. Taking a second round of locks part-way through this transaction
             * would be taking them in an order nothing else follows, which is exactly how the
             * queueing above turns back into a deadlock.
             */
            $tripIds = array_unique(array_filter([
                $offer->scheduled_trip_id,
                $switchFrom?->scheduled_trip_id,
                ...$alsoReleasing->pluck('scheduled_trip_id')->all(),
            ]));

            sort($tripIds);

            /*
             * The same eager-load set `ApproveSeatRequestAction` uses, and deliberately copied
             * from it: both paths allocate a seat and then build the group, so they need the same
             * relations. Discovering them one lazy-load exception at a time is how they drift.
             */
            $locked = ScheduledTrip::query()
                ->with('commuteOffer.driverProfile', 'commuteOffer.locations', 'commuteOffer.schedule')
                ->whereIn('id', $tripIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $trip = $locked[$offer->scheduled_trip_id] ?? ScheduledTrip::query()
                ->whereKey($offer->scheduled_trip_id)
                ->lockForUpdate()
                ->firstOrFail();

            // 2. Re-read the offer under that lock. By now somebody may have won it.
            $offer->refresh();

            if (! $offer->status->isLive()) {
                /*
                 * Not an error from her point of view — she is being told the truth about a race
                 * she lost — but it has to be a refusal, because the alternative is returning a
                 * booking that does not exist. The code says which so the client can say
                 * "somebody was quicker" rather than "something went wrong".
                 */
                throw DomainException::of(ErrorCode::SeatOfferClosed, fields: [
                    'status' => [$offer->status->value],
                ]);
            }

            $request = $offer->seatRequest;

            $groupedDay = $offer->source === SeatOfferSource::DriverResume && $request?->status === SeatRequestStatus::Approved;

            if ($request === null || ($request->status !== SeatRequestStatus::Waitlisted && ! $groupedDay && ! $this->stillWaitsFor($request, $offer, $trip))) {
                throw DomainException::of(ErrorCode::SeatOfferClosed, fields: [
                    'status' => [SeatOfferStatus::Ineligible->value],
                ]);
            }

            /*
             * 3. The seat has to still be there. Read under the lock, so this is the live figure
             *    rather than the one the fan-out saw.
             *
             * 🔴 This is the check that makes the fan-out safe: the offer going out to five people
             * promises nothing, and the seat is allocated here, once.
             */
            /*
             * 🔴 v3: "Atomic switch must never create two overlapping confirmed bookings."
             *
             * Checked under the lock, and checked for a plain acceptance too — not only for a
             * switch. Somebody who is already riding this exact day does not need a second seat on
             * it, and the honest answer is to refuse rather than to take a seat she cannot use and
             * charge her for it. A switch AWAY from this day is excluded, because that booking is
             * about to be released a few lines below.
             */
            $alreadyRiding = Booking::query()
                ->where('scheduled_trip_id', $trip->id)
                ->where('passenger_user_id', $request->passenger_user_id)
                ->where('status', BookingStatus::Confirmed->value)
                ->when($switchFrom !== null, fn ($query) => $query->whereKeyNot($switchFrom->id))
                ->exists();

            if ($alreadyRiding) {
                $this->close($offer, SeatOfferStatus::Ineligible, SeatOfferClosedReason::AlreadyBooked);

                throw DomainException::of(ErrorCode::AlreadyBooked);
            }

            /*
             * 🔴 The per-time-slot guard (BOOK-17, Feature 03 R-3): not a seat that overlaps one she
             * holds on ANOTHER commute. The check above is this exact day only; this is everything
             * at the same time.
             *
             * A switch is the exception and the reason for `$except`: the booking she is leaving —
             * and, for a recurring switch, every other day she is giving up — is released a few
             * lines below in this same transaction, and that overlap is the switch itself. The
             * offer is NOT closed on a refusal: the answer for her is "switch", and the client
             * offers it with `error.fields.overlapsBookingId`.
             */
            SameTimeBookings::assertNone($trip, $request->passenger_user_id, array_values(array_filter([
                $switchFrom?->getKey(),
                ...$alsoReleasing->pluck('id')->all(),
            ])));

            $replaced = $this->releaseReplacedSeat($offer, $trip);

            if ($replaced !== null) {
                $trip->refresh();
            }

            if ($trip->seats_taken + $request->seats > $trip->seats_total) {
                $this->close($offer, SeatOfferStatus::TakenByOther, SeatOfferClosedReason::SeatTaken);

                throw DomainException::of(ErrorCode::SeatOfferClosed, fields: [
                    'status' => [SeatOfferStatus::TakenByOther->value],
                ]);
            }

            // 4. She wins. The request becomes approved — the driver already approved her onto the
            //    waiting list, so there is no second decision to wait for.
            $standing = SeatRequest::query()
                ->where('passenger_user_id', $request->passenger_user_id)
                ->where('commute_offer_id', $request->commute_offer_id)
                ->where('status', SeatRequestStatus::Approved->value)
                ->whereKeyNot($request->getKey())
                ->first();

            $request->forceFill([
                'status' => $standing === null ? SeatRequestStatus::Approved->value : SeatRequestStatus::Ended->value,
                'responded_at' => now(),
            ])->save();

            WaitingList::afterSeatTaken($request, $offer->scope, Weekday::of($trip->trip_date));

            $offer->loadMissing('scheduledTrip.commuteOffer');
            $group = $this->addMember->groupFor($trip->commuteOffer);

            $booking = $this->createBooking->execute($standing ?? $request, $trip, $group);

            /*
             * `increment` rather than `$trip->seats_taken + $n` (pitfall #2): the former is one
             * atomic statement, the latter writes back a figure read before the lock was taken by
             * anybody else.
             */
            $trip->increment('seats_taken', $request->seats);

            // Her agreed points join this day's route (v5 §3). Bumped, not rebuilt: see
            // {@see BuildNavigationItineraryAction} on why a provider call cannot happen here.
            $this->itinerary->bump($trip->getKey());

            $this->addMember->withDays($standing ?? $request, $trip->commuteOffer, $this->committedDays($standing ?? $request, $offer, $trip, (string) $group->getKey()));

            $released = [];

            if ($switchFrom !== null) {
                $this->releaseOldSeat($switchFrom, $booking, $reason, $joinOldWaitlist, $scope);

                /*
                 * 🔴 Every other day she holds on the old commute, for a recurring-scope switch.
                 *
                 * She ends up with ONE new seat and loses all of these, and that is what she asked
                 * for — v5 §231 is explicit that replacement capacity is not guaranteed on days she
                 * has not confirmed, so the honest thing is to do it and report the cost rather
                 * than pretend one offer covers a month.
                 *
                 * `joinOldWaitlist: false` on each: her place on that list is added once, scoped to
                 * the whole recurrence, by the call above. Re-adding per day would put her on the
                 * same list five times.
                 */
                foreach ($alsoReleasing as $other) {
                    $other->setRelation('scheduledTrip', $locked[$other->scheduled_trip_id] ?? $other->scheduledTrip);

                    $this->releaseOldSeat($other, $booking, $reason, joinOldWaitlist: false, scope: $scope);

                    $released[] = $other->scheduledTrip->trip_date->toDateString();
                }
            }

            $this->close($offer, SeatOfferStatus::Accepted);

            // BOOK-34: her other pending requests at this time become waiting-list applications,
            // and a one-day request on a day this filled can only be one now (R-4).
            RequestKinds::afterConfirmation($request->passenger_user_id, [$booking]);
            RequestKinds::afterSeatsTaken([$trip]);

            /*
             * 🔴 She won it, and everybody else watching this day finds out at the same moment.
             *
             * In this transaction with the allocation, so the announcement and the seat cannot
             * disagree: a client told somebody took the seat when the acceptance rolled back would
             * stop showing an offer that is still live.
             *
             * Deduped on the offer, which is the identity of the state change — one offer can be
             * accepted exactly once.
             */
            Outbox::record(
                OutboxEventType::OfferAccepted,
                Outbox::occurrenceChannel((string) $trip->getKey()),
                [
                    'occurrenceId' => (string) $trip->getKey(),
                    'offerId' => (string) $offer->getKey(),
                    'releaseEventId' => (string) $offer->release_event_id,
                    'seatsRemaining' => max(0, (int) $trip->seats_total - (int) $trip->refresh()->seats_taken),
                ],
                dedupeKey: 'offer.accepted:'.$offer->getKey(),
            );

            /*
             * 5. Everybody else offered this seat learns it is gone — in the same transaction, so
             *    nobody is left holding an offer for a seat that no longer exists even if this
             *    rolls back.
             */
            $seatsLeft = max(0, (int) $trip->seats_total - (int) $trip->seats_taken);

            $losers = $replaced !== null ? collect() : SeatOffer::query()
                ->where('scheduled_trip_id', $trip->id)
                ->whereKeyNot($offer->id)
                ->whereNull('replaces_booking_id')
                ->whereHas('seatRequest', fn ($query) => $query->where('seats', '>', $seatsLeft))
                ->open()
                ->pluck('id');

            SeatOffer::query()
                ->whereIn('id', $losers->all())
                ->update([
                    'status' => SeatOfferStatus::TakenByOther->value,
                    'closed_at' => now(),
                    'closed_reason' => SeatOfferClosedReason::SeatTaken->value,
                ]);

            /*
             * 🔴 Each woman who lost the race is told on her own channel, and told WHICH — somebody
             * was quicker, not "the seat stopped existing". The enum keeps those apart precisely so
             * she is not told she keeps losing races she never ran, and an event that collapsed
             * them would undo that on the one surface where she finds out fastest.
             *
             * Her own channel rather than the occurrence's: she may have no booking on this day at
             * all, and "you lost this seat" is news about her.
             */
            foreach ($losers as $loserOfferId) {
                $loser = SeatOffer::query()->whereKey($loserOfferId)->with('seatRequest')->first();

                if ($loser?->seatRequest === null) {
                    continue;
                }

                Outbox::record(
                    OutboxEventType::OfferClosed,
                    Outbox::userChannel((string) $loser->seatRequest->passenger_user_id),
                    [
                        'offerId' => (string) $loserOfferId,
                        'occurrenceId' => (string) $trip->getKey(),
                        // 🔴 Which kind of closure. Losing a race and the seat vanishing are
                        // different things to be told.
                        'reason' => SeatOfferStatus::TakenByOther->value,
                        'closedReason' => SeatOfferClosedReason::SeatTaken->value,
                        'stillWaiting' => true,
                    ],
                    dedupeKey: 'offer.closed:'.$loserOfferId,
                );
            }

            if ($replaced !== null) {
                $this->tellDriverReplaced($trip, $request, NotificationType::SeatReplacementAccepted);
            }

            if ($offer->head_start_until !== null) {
                $this->tellDriverSwapTaken($trip, $request, $offer);
            }

            CardChanges::of((string) $request->passenger_user_id, CardKind::SeatOffer, (string) $offer->getKey())
                ->add((string) $request->passenger_user_id, CardKind::Booking, (string) $booking->getKey())
                ->add((string) $booking->driver_profile_id, CardKind::Booking, (string) $booking->getKey())
                ->flush();

            return new SeatAcceptance($booking, $released);
        });
    }

    /**
     * Every other future day she holds on the commute she is leaving.
     *
     * 🔴 All of them, not the matching weekday. v5 §231 says to release "old affected future
     * bookings", and what she is giving up is a standing arrangement rather than a Tuesday habit —
     * a recurring member's days are whichever ones her agreement covers, and a filter on the
     * switched day's weekday would leave her holding the rest of a commute she has just left.
     *
     * ⚠️ Future only. A day already past, under way, or finished is not hers to give up, and
     * reaching into one would rewrite a journey that happened.
     *
     * @return Collection<int, Booking>
     */
    private function herOtherFutureDays(Booking $switchFrom): EloquentCollection
    {
        return Booking::query()
            ->where('passenger_user_id', $switchFrom->passenger_user_id)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereKeyNot($switchFrom->getKey())
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->where('commute_offer_id', $switchFrom->scheduledTrip?->commute_offer_id)
                ->where('departure_at', '>', now())
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->select('id'))
            ->with('scheduledTrip', 'seatRequest')
            // Sorted so the released dates come back in the order she will read them.
            ->orderBy('scheduled_trip_id')
            ->get();
    }

    /**
     * The day she is accepting onto, if it is already frozen, has to survive her two points.
     *
     * Silent outside the lock window and silent on a day with no promised arrival: before the lock
     * nothing is frozen, and nothing is refused against null.
     */
    private function assertKeepsTheFrozenPromise(SeatOffer $offer): void
    {
        if ($offer->replaces_booking_id !== null) {
            $replaced = $offer->replacedBooking()->first();
            $trip = $offer->scheduledTrip()->first();
            $member = $offer->seatRequest()->first();

            if ($replaced !== null && $trip !== null && $member !== null) {
                ReplacementRule::assertChangesNobody($replaced, $member, $trip);
            }

            return;
        }

        $trip = ScheduledTrip::query()
            ->whereKey($offer->scheduled_trip_id)
            ->with('commuteOffer.locations')
            ->first();

        if ($trip === null || ! ScheduleLock::isLocked($trip)) {
            return;
        }

        $request = $offer->seatRequest;

        if ($request === null) {
            return;
        }

        ScheduleLock::assertNewRiderKeepsThePromise(
            $this->itinerary,
            $trip,
            new Coordinate((float) $request->requested_pickup_lat, (float) $request->requested_pickup_lng),
            $request->requested_pickup_label,
            new Coordinate((float) $request->requested_dropoff_lat, (float) $request->requested_dropoff_lng),
            $request->requested_dropoff_label,
        );
    }

    /**
     * Give up the seat she is leaving, in the same transaction that gave her the new one.
     *
     * 🔴 "Atomic switch must never create two overlapping confirmed bookings" (v3). Here that is
     * structural rather than checked: the new booking and this release are one transaction, so
     * there is no instant at which both are confirmed, and if anything below fails she keeps the
     * seat she had rather than losing both.
     *
     * The old trip is already locked by the caller — in sorted id order with the new one — so the
     * seat count below cannot be read by anybody else between this read and the write.
     */
    private function releaseOldSeat(
        Booking $old,
        Booking $replacement,
        SwitchReason $reason,
        bool $joinOldWaitlist,
        SwitchScope $scope = SwitchScope::ThisDate,
    ): void {
        $oldTrip = $old->scheduledTrip;

        $old->forceFill([
            /*
             * 🔴 A driver-delay switch is recorded as cancelled by the DRIVER, not by her.
             *
             * That is the true actor, and it is what keeps a driver's lateness out of a passenger's
             * own cancellation history — which matters because that history is what a future driver
             * reads when deciding whether to accept her.
             */
            'status' => $reason->cancelledByDriver()
                ? BookingStatus::CancelledByDriver->value
                : BookingStatus::CancelledByPassenger->value,
            'cancelled_at' => now(),
            'cancelled_reason' => $reason->value,
            'cancel_code' => CancelCode::Switched->value,
            /*
             * v3: "`DRIVER_DELAY_SWITCH` and driver-fault exit carry **no passenger cancellation
             * fee**." Voluntary follows the normal policy, which is the same config figure every
             * other cancellation uses — so there is one fee number in the system, and this decides
             * only whether it applies.
             */
            'cancellation_fee_piastres' => $reason->chargesPassenger()
                ? (int) config('rafeeq.booking.cancellation_fee_piastres')
                : 0,
        ])->save();

        // PAY-29 (F-10): she switched because he was late — 25 % of her seat on the driver.
        if ($reason === SwitchReason::DriverDelay) {
            DriverFees::charge($old, DriverFees::LATE, FeeSettings::driverLatePercent(), 'PAY-29');
        }

        // Never below zero, however the data got there.
        $release = min($old->seats_reserved, $oldTrip->seats_taken);

        if ($release > 0) {
            $oldTrip->decrement('seats_taken', $release);

            // Her old seat is somebody else's chance, offered on the way out.
            $this->offerSeat->forTrip($oldTrip->refresh(), $release);
        }

        // The day she left no longer has her two stops on it either.
        $this->itinerary->bump($oldTrip->getKey());

        /*
         * 🔴 A late switch costs her what a late cancellation would, and this is a loophole being
         * closed rather than a feature being added.
         *
         * This Action releases the old seat itself instead of going through
         * {@see CancelBookingAction}, so the reliability record written there never saw a switch —
         * which meant a passenger could avoid the mark by switching to another commute the night
         * before rather than cancelling. The seat is just as empty either way, and somebody still
         * drives to a kerb for nobody.
         *
         * `chargesPassenger()` is the predicate, deliberately: it already draws the line v5 draws —
         * voluntary follows the normal policy, a driver-delay exit carries nothing — so the two
         * cannot drift apart.
         */
        if ($reason->chargesPassenger()
            && $oldTrip->departure_at !== null
            && now()->diffInHours($oldTrip->departure_at, absolute: false) <= ReliabilityLedger::lateCancellationHours()) {
            ReliabilityLedger::record(
                $old->passenger_user_id,
                ReliabilityEventKind::PassengerCancelledLate,
                booking: $old,
                commuteOfferId: $oldTrip->commute_offer_id,
            );
        }

        BookingEventLog::record(
            $old,
            BookingEventType::Cancelled,
            $reason->cancelledByDriver() ? BookingActorType::Driver : BookingActorType::Passenger,
            $old->passenger_user_id,
            from: BookingStatus::Confirmed,
            /*
             * The link between the two bookings lives here rather than in a column. It is read by
             * support when somebody asks "what happened to my Tuesday", and a dedicated column
             * would be a second place to keep the same fact in step.
             */
            metadata: [
                'switch_reason' => $reason->value,
                'switched_to_booking_id' => $replacement->id,
            ],
        );

        if ($joinOldWaitlist) {
            $this->rejoinOldWaitlist($old, $scope);
        }
    }

    /**
     * Put her back on the old driver's waiting list, if she asked during the switch.
     *
     * 🔴 Without that driver's approval, and v3 says so outright: "If yes, backend re-adds
     * automatically **without old driver's approval**." It is not a loophole — she already held a
     * seat in that car, so the driver's consent was given and has not been withdrawn.
     *
     * 🔴 And it reserves nothing. v3: "no guarantee old recurring seat can be reclaimed... Old
     * passenger may only regain seat when it becomes free and receives a new offer." So she joins
     * the list and waits like everybody else.
     *
     * 🔴 **Scoped to match what she gave up**, which v5 §150 asks for in as many words: *"For
     * per-date switches scope membership to that date; recurring scope must reflect selected future
     * weekdays."* A single-date switch puts her back on the list for that one morning. A recurring
     * switch puts her back for the whole pattern — no named day, carrying the weekdays her old
     * request covered — because a membership pinned to the one Tuesday she happened to switch off
     * would never offer her the Wednesday she also just lost.
     */
    private function rejoinOldWaitlist(Booking $old, SwitchScope $scope): void
    {
        $previous = $old->seatRequest;

        if ($previous === null) {
            return;
        }

        $rejoined = $previous->replicate([
            'status', 'responded_by', 'responded_at', 'response_note',
            'active_request_key', 'expires_at',
        ]);

        $rejoined->status = SeatRequestStatus::Waitlisted->value;
        /*
         * Null for a recurring switch: a waiting request with no single day is the shape the
         * fan-out treats as "any day of this commute she committed to" — see
         * {@see WaitlistEligibility::requestsForTrip()}, which admits exactly
         * that alongside a request naming this day.
         */
        $rejoined->scheduled_trip_id = $scope->reachesFutureDays() ? null : $old->scheduled_trip_id;
        $rejoined->expires_at = null;
        $rejoined->save();

        WaitingList::joinAll($rejoined);
    }

    private function releaseReplacedSeat(SeatOffer $offer, ScheduledTrip $trip): ?Booking
    {
        if ($offer->replaces_booking_id === null) {
            return null;
        }

        $replaced = Booking::query()->whereKey($offer->replaces_booking_id)->lockForUpdate()->first();

        if ($replaced === null
            || $replaced->status !== BookingStatus::Confirmed
            || $trip->status !== ScheduledTripStatus::Scheduled
            || $trip->departure_at->isPast()) {
            throw DomainException::of(ErrorCode::SeatOfferClosed, fields: [
                'status' => [SeatOfferStatus::Closed->value],
            ]);
        }

        return $this->cancelBooking->byReplacement($replaced, (string) $replaced->driver_profile_id);
    }

    private function tellDriverReplaced(ScheduledTrip $trip, SeatRequest $request, NotificationType $type): void
    {
        $driver = $trip->commuteOffer?->driverProfile?->user;

        if ($driver !== null) {
            Notifier::send($driver, $type, [
                'name' => $request->passenger?->public_first_name ?? '',
                'date' => $trip->trip_date->format('j/n'),
            ], ['tripId' => $trip->getKey()]);
        }
    }

    private function stillWaitsFor(SeatRequest $request, SeatOffer $offer, ScheduledTrip $trip): bool
    {
        if ($request->status !== SeatRequestStatus::Approved) {
            return false;
        }

        return in_array(Weekday::of($trip->trip_date), WaitingList::weekdays($request), true)
            || SeatOffer::query()
                ->where('release_event_id', $offer->release_event_id)
                ->where('seat_request_id', $request->getKey())
                ->where('status', SeatOfferStatus::Accepted->value)
                ->exists();
    }

    private function committedDays(SeatRequest $member, SeatOffer $offer, ScheduledTrip $trip, string $groupId): ?int
    {
        if ($offer->source === SeatOfferSource::DriverResume || $member->commitment !== SeatRequestCommitment::EveryWeek) {
            return $member->requested_days_mask;
        }

        $current = GroupMember::query()
            ->where('commute_group_id', $groupId)
            ->where('user_id', $member->passenger_user_id)
            ->where('status', GroupMemberStatus::Active->value)
            ->value('committed_days_mask');

        if ($offer->scope === SeatOfferScope::EveryWeekday) {
            return (int) $current | Weekday::of($trip->trip_date)->bit();
        }

        return $current === null ? null : (int) $current;
    }

    private function tellDriverSwapTaken(ScheduledTrip $trip, SeatRequest $request, SeatOffer $offer): void
    {
        $driver = $trip->commuteOffer?->driverProfile?->user;

        if ($driver !== null) {
            Notifier::send($driver, NotificationType::SwapOfferTaken, [
                'name' => $request->passenger?->public_first_name ?? '',
            ], [
                'tripId' => $trip->getKey(),
                'commuteId' => $trip->commute_offer_id,
                'seatRequestId' => $request->getKey(),
            ], dedupeKey: "swap_offer_taken:{$offer->release_event_id}");
        }
    }

    private function close(SeatOffer $offer, SeatOfferStatus $status, ?SeatOfferClosedReason $reason = null): void
    {
        $offer->forceFill([
            'status' => $status->value,
            'closed_at' => now(),
            'closed_reason' => $reason?->value,
        ])->save();
    }
}
