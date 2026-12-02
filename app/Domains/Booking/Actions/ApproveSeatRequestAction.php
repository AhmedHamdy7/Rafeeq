<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\RequestGroup;
use App\Domains\Booking\Support\RequestKinds;
use App\Domains\Booking\Support\SameTimeBookings;
use App\Domains\Booking\Support\SeatApproval;
use App\Domains\Booking\Support\SeatAvailabilityChecker;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Commute\Support\ScheduleLock;
use App\Domains\Geo\Support\RouteLookups;
use App\Domains\Group\Actions\AddMemberToGroupAction;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Support\DriverCommission;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 🔴 A driver approving a seat request. The most concurrency-sensitive operation
 * in the system.
 *
 * Pitfall #1, stated plainly: two approvals arrive in the same millisecond, both
 * read `seats_taken = 2` of 3, both pass the check, and a three-seat car is
 * carrying four people. No amount of application logic outside a lock prevents
 * this, because the gap between reading and writing is where it happens.
 *
 * So every trip row is locked BEFORE it is read, and every check runs inside that
 * lock:
 *
 *   1. `lockForUpdate()` on the trip — the second approval waits here
 *   2. the checks, now against a value nobody else can change
 *   3. the booking, the seat increment and the group membership
 *   4. commit, which releases the lock and lets the next one see the new count
 *
 * The lock is on `scheduled_trips` and nothing wider (pitfall #4): locking the
 * offer would stop every booking on every day of that commute, and locking
 * nothing at all is the bug above.
 *
 * `increment()` rather than `$trip->seats_taken + $n` (pitfall #2): the former is
 * one atomic SQL statement, the latter is a read and a write with a gap between
 * them — the same bug one level down.
 *
 * Notifications are NOT sent here (pitfall #3). Sending inside the transaction
 * means a rollback leaves a message already delivered about a booking that does
 * not exist, and it holds the lock open for the length of a network call.
 *
 * ---
 *
 * **Trial and recurring are the same operation.** A trial asked for one day; a
 * recurring member asked for a pattern of days. Both mean "seat me on the days I
 * asked for", so both run the same loop — and the Bible's scene 10 is explicit
 * that approving a recurring request generates bookings for the upcoming trips and
 * turns a trial rider into a member.
 *
 * Where they differ is what a full day means. For a trial there is only one day,
 * so if it cannot be seated the approval fails and the driver is told. For a
 * recurring membership over thirty days, refusing the whole thing because one
 * Wednesday is full would make recurring commitment nearly impossible — so those
 * days are skipped and reported in {@see SeatApproval::$skipped}.
 *
 * 🔴 Multiple locks are taken in ONE order, ascending by `trip_date`. Two
 * recurring approvals on the same commute would otherwise be able to take the
 * same two locks in opposite orders and deadlock. Consistent ordering is the whole
 * defence, and it is why the trips are re-read inside the transaction with
 * `orderBy('trip_date')` rather than locked in whatever order they were found.
 */
final readonly class ApproveSeatRequestAction
{
    public function __construct(
        private SeatAvailabilityChecker $availability,
        private CreateBookingAction $createBooking,
        private AddMemberToGroupAction $addMember,
        private BuildNavigationItineraryAction $itinerary,
    ) {}

    /**
     * @param  bool  $driverDecides  false when the driver's yes was given earlier — a passenger
     *                               accepting a counteroffer — so the Friday deadline is judged
     *                               when the driver made the offer, and a passenger is never shown
     *                               the driver's debt as the reason she has no seat
     */
    public function execute(SeatRequest $request, User $approver, bool $driverDecides = true): SeatApproval
    {
        if ($request->status !== SeatRequestStatus::Pending
            && $request->status !== SeatRequestStatus::Waitlisted) {
            throw DomainException::of(ErrorCode::SeatRequestNotPending, fields: array_filter([
                'status' => [strtoupper($request->status->value)],
                'expiredAt' => $request->status === SeatRequestStatus::Expired && $request->expires_at !== null
                    ? [$request->expires_at->toIso8601String()]
                    : null,
            ]));
        }

        /*
         * 🔴 A driver whose commission is unpaid past its Friday takes no NEW riders (PAY-12).
         * Checked against the commute's driver rather than the approver, so the rule follows the
         * money whoever presses the button.
         */
        if ($driverDecides) {
            CommuteGuards::assertCommuteNotPaused($request->commute_offer_id);
            DriverCommission::assertNotOverdue((string) CommuteOffer::query()->whereKey($request->commute_offer_id)->value('driver_profile_id'));
        }

        /*
         * 🔴 An expired request cannot be approved, checked here rather than relied on from a
         * sweep.
         *
         * Only a request to join a run already moving carries a deadline now — **three minutes**
         * (Feature 03 v5 §416); every other request stays open until it is answered (R-4). The
         * sweep runs every minute, so between its expiry and the sweep there is a stretch in which
         * a driver could still approve it — seating somebody who had been told, correctly, that
         * her question had timed out.
         *
         * Enforcing it on read makes the rule true whatever the sweep's cadence, which is the
         * property worth having: the window is three minutes because the question is about where
         * the car is now, and answering it an hour later answers something else.
         */
        if ($request->expires_at !== null && $request->expires_at->isPast()) {
            throw DomainException::of(ErrorCode::SeatRequestNotPending, fields: [
                'expiredAt' => [$request->expires_at->toIso8601String()],
            ]);
        }

        // Read outside the transaction: choosing WHICH days are candidates needs
        // no lock, and doing it inside would hold every lock for longer than the
        // writes require.
        $tripIds = $this->candidateTripIds($request);

        if ($tripIds === []) {
            // Nothing to seat them on at all — no day they asked for still exists
            // and is open.
            throw DomainException::of(ErrorCode::SeatUnavailable);
        }

        /*
         * 🔴 Inside the 12-hour window, one more rider may not push the day's promised arrival past
         * what the people already on board were promised (Feature 03 v5: "New bookings after lock
         * only when compatible with frozen commitments").
         *
         * Outside the transaction, like the candidate read above and for a stronger reason: the
         * check composes the day's itinerary, which calls the routing provider once per leg. Doing
         * that under the lock on `seats_taken` would put a third party's latency inside the busiest
         * lock in the system. {@see ScheduleLock} documents the small race that buys.
         */
        $breaking = $this->daysBreakingThePromise($request, $tripIds);

        return DB::transaction(function () use ($request, $approver, $tripIds, $breaking): SeatApproval {
            /*
             * The lock, in one consistent order. Everything below reads values no
             * other transaction can change until this one commits — which is the
             * entire difference between correct and the bug described above.
             */
            $trips = ScheduledTrip::query()
                ->with('commuteOffer.driverProfile', 'commuteOffer.locations', 'commuteOffer.schedule')
                ->whereIn('id', $tripIds)
                ->orderBy('trip_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $current = SeatRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail(['id', 'status'])->status;

            if ($current !== SeatRequestStatus::Pending && $current !== SeatRequestStatus::Waitlisted) {
                throw DomainException::of(ErrorCode::SeatRequestNotPending, fields: ['status' => [strtoupper($current->value)]]);
            }

            $offer = $trips->first()->commuteOffer;

            // Created before the bookings so each booking can name its group, and
            // before the request is answered so a failure here leaves no trace.
            $group = $this->addMember->groupFor($offer);

            // Marked answered BEFORE the bookings are created, because a booking's
            // audit event records who approved it and reads that from here. The
            // Bible's reference sketch does it the other way round, which would
            // log a confirmation by nobody.
            $request->forceFill([
                'status' => SeatRequestStatus::Approved->value,
                'responded_by' => $approver->id,
                'responded_at' => now(),
            ])->save();

            WaitingList::leave($request);

            /** @var array<int, Booking> $bookings */
            $bookings = [];
            $skipped = [];
            $codes = [];

            $waiting = [];

            foreach ($trips as $trip) {
                if (isset($breaking[$trip->getKey()])) {
                    $skipped[$trip->trip_date->toDateString()] = SeatApproval::BREAKS_ARRIVAL;
                    $codes[$trip->trip_date->toDateString()] = $breaking[$trip->getKey()]->errorCode->value;
                    $waiting[] = $trip;

                    continue;
                }

                $refusal = $this->refusalFor($trip, $request);

                if ($refusal !== null) {
                    $isFull = $refusal === ErrorCode::SeatUnavailable;

                    $skipped[$trip->trip_date->toDateString()] = $isFull ? SeatApproval::FULL : SeatApproval::UNAVAILABLE;
                    $codes[$trip->trip_date->toDateString()] = $refusal->value;

                    if ($isFull) {
                        $waiting[] = $trip;
                    }

                    continue;
                }

                $bookings[] = $this->createBooking->execute($request, $trip, $group);

                // Atomic in SQL. The CHECK constraint on the table is the last
                // line of defence if this ever runs without the lock.
                $trip->increment('seats_taken', $request->seats);

                /*
                 * Her two agreed points are now part of the day's route (Feature 03 v5 §3). Marked
                 * out of date rather than rebuilt here: a rebuild calls a routing provider once per
                 * leg, and this transaction holds the seat lock — the busiest lock in the system.
                 */
                $this->itinerary->bump($trip->getKey());
            }

            /*
             * 🔴 BOOK-34 (Feature 03 R-3): she is confirmed now, so her other pending seat requests
             * for an overlapping time become applications to those drivers' waiting lists. And a
             * one-day request on a day this approval just filled can only be an application now
             * (R-4: "…or the seat is filled"). Inside the transaction, so a rollback undoes both.
             */
            if ($bookings !== []) {
                RequestKinds::afterConfirmation($request->passenger_user_id, $bookings);
                RequestKinds::afterSeatsTaken($trips);
            }

            if ($bookings === []) {
                /*
                 * Not one day could be seated. Thrown rather than returned as an
                 * empty approval: the transaction rolls back, so the request stays
                 * open for a day when a seat does free up, and the driver is told
                 * why instead of being shown a membership with no rides in it.
                 */
                throw DomainException::of(ErrorCode::SeatUnavailable, fields: [
                    'skippedDays' => array_keys($skipped),
                ]);
            }

            // Last, because it is the one write that should not exist if any of
            // the above failed: a member of a group they have no booking in.
            $member = $this->addMember->execute($request, $offer);

            // Inside the transaction on purpose: if anything above had thrown, the passenger
            // must not be told they have a seat. The push itself waits for the commit.
            $this->waitForSkippedDays($request, $waiting);

            if ($waiting === []) {
                Notifier::send($request->passenger, NotificationType::SeatApproved,
                    ['name' => $offer->driverProfile->user->public_first_name],
                    ['seatRequestId' => $request->id, 'commuteId' => $offer->id, ...($request->request_group_id === null ? [] : ['requestGroupId' => $request->request_group_id])],
                    dedupeKey: 'seat_approved:'.RequestGroup::key($request),
                );
            } else {
                Notifier::send($request->passenger, NotificationType::SeatApprovedPartly, [
                    'seated' => count($bookings),
                    'days' => implode(', ', array_map(fn (ScheduledTrip $day): string => $day->trip_date->format('j/n'), $waiting)),
                ], [
                    'seatRequestId' => $request->id,
                    'commuteId' => $offer->id,
                    'seatedDays' => count($bookings),
                    'skippedDays' => implode(',', array_map(fn (ScheduledTrip $day): string => $day->trip_date->toDateString(), $waiting)),
                    ...($request->request_group_id === null ? [] : ['requestGroupId' => $request->request_group_id]),
                ], dedupeKey: 'seat_approved:'.RequestGroup::key($request));
            }

            $changes = CardChanges::of((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->id)
                ->add((string) $approver->id, CardKind::SeatRequest, (string) $request->id);

            foreach ($bookings as $booking) {
                $changes->add((string) $request->passenger_user_id, CardKind::Booking, (string) $booking->getKey());
            }

            $changes->flush();

            return new SeatApproval($request, $member, $bookings, $skipped, $codes);
        });
    }

    /**
     * Every candidate day already inside its lock window has to survive this rider.
     *
     * 🔴 Only the locked ones are judged. Before the lock nothing is frozen, and refusing a booking
     * three weeks out because a straight-line estimate said two minutes late would turn an estimate
     * into a promise — see {@see ScheduleLock} on why the window is the line.
     *
     * @param  array<int, string>  $tripIds
     */
    public function breaksFrozenPromise(SeatRequest $request): bool
    {
        return $this->frozenBlockReason($request) !== null;
    }

    /**
     * Why accepting is blocked by the lock: `promised_arrival`, `frozen_pickup`, or null.
     */
    public function frozenBlockReason(SeatRequest $request): ?string
    {
        $tripIds = $this->candidateTripIds($request);

        try {
            $breaking = $this->daysBreakingThePromise($request, $tripIds);
        } catch (DomainException $refused) {
            return $this->reasonFor($refused);
        }

        if ($tripIds === [] || count($breaking) !== count($tripIds)) {
            return null;
        }

        return $this->reasonFor(reset($breaking));
    }

    private function reasonFor(DomainException $refused): string
    {
        return match ($refused->errorCode) {
            ErrorCode::BookingMovesFrozenPickup => 'frozen_pickup',
            ErrorCode::BookingBreaksFrozenPromise => 'promised_arrival',
            default => throw $refused,
        };
    }

    /**
     * @return array<string, DomainException>
     */
    private function daysBreakingThePromise(SeatRequest $request, array $tripIds): array
    {
        $locked = $tripIds === [] ? [] : app(RouteLookups::class)->remember('locked-days:'.implode(',', $tripIds), fn () => ScheduledTrip::query()
            ->whereIn('id', $tripIds)
            ->get()
            ->filter(fn (ScheduledTrip $trip): bool => ScheduleLock::isLocked($trip))
            ->load('commuteOffer.locations'));

        $pickup = new Coordinate((float) $request->requested_pickup_lat, (float) $request->requested_pickup_lng);
        $dropoff = new Coordinate((float) $request->requested_dropoff_lat, (float) $request->requested_dropoff_lng);
        $breaking = [];

        foreach ($locked as $trip) {
            try {
                ScheduleLock::assertNewRiderKeepsThePromise(
                    $this->itinerary,
                    $trip,
                    $pickup,
                    $request->requested_pickup_label,
                    $dropoff,
                    $request->requested_dropoff_label,
                );
            } catch (DomainException $refused) {
                if ($request->isSingleDay()) {
                    throw $refused;
                }

                $breaking[$trip->getKey()] = $refused;
            }
        }

        return $breaking;
    }

    private function waitForSkippedDays(SeatRequest $request, array $days): void
    {
        if ($days === []) {
            return;
        }

        foreach ($days as $day) {
            $waiting = $request->replicate(['status', 'responded_by', 'responded_at', 'response_note', 'active_request_key', 'expires_at']);

            $waiting->forceFill([
                'status' => SeatRequestStatus::Waitlisted->value,
                'scheduled_trip_id' => $day->getKey(),
                'commitment' => SeatRequestCommitment::OneRide->value,
                'requested_days_mask' => null,
                'dates' => null,
                'responded_at' => now(),
                'expires_at' => null,
            ])->save();

            WaitingList::joinAll($waiting);
        }
    }

    private function candidateTripIds(SeatRequest $request): array
    {
        if ($request->commitment === SeatRequestCommitment::OneRide && ! $request->isSingleDay()) {
            $dates = $request->dates ?? [];

            return $this->upcomingTrips($request)
                ->filter(fn (ScheduledTrip $trip) => in_array($trip->trip_date->toDateString(), $dates, true))
                ->pluck('id')
                ->all();
        }

        if ($request->commitment === SeatRequestCommitment::OneRide) {
            return $request->scheduled_trip_id === null
                ? []
                : [$request->scheduled_trip_id];
        }

        $mask = $request->requested_days_mask === null
            ? null
            : DaysMask::fromBits($request->requested_days_mask);

        return $this->upcomingTrips($request)
            ->filter(fn (ScheduledTrip $trip) => $mask === null || $mask->includesDate($trip->trip_date))
            ->pluck('id')
            ->all();
    }

    /**
     * @return Collection<int, ScheduledTrip>
     */
    private function upcomingTrips(SeatRequest $request): Collection
    {
        /*
         * Bounded by the same horizon that generates the trips. Seating "every
         * future trip" would mean seating whatever the generator happens to have
         * produced, which is a different number every day — and the days beyond it
         * do not exist yet to be booked.
         */
        $horizon = now()->addDays((int) config('rafeeq.booking.recurring_horizon_days'));

        return app(RouteLookups::class)->remember('upcoming-days:'.$request->commute_offer_id, fn () => ScheduledTrip::query()
            ->where('commute_offer_id', $request->commute_offer_id)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->where('departure_at', '<=', $horizon)
            ->orderBy('trip_date')
            ->orderBy('id')
            ->get());
    }

    /**
     * Why this one day cannot be seated, or null if it can.
     *
     * The checks are the same ones a trial approval runs; what differs is that the
     * answer is returned rather than thrown, so a recurring approval can skip a
     * full Wednesday and carry on. The DomainException is caught rather than each
     * condition being re-tested here — one implementation of "can this seat be
     * taken", asked in two ways.
     */
    private function refusalFor(ScheduledTrip $trip, SeatRequest $request): ?ErrorCode
    {
        try {
            $this->availability->assertTripIsBookable($trip);
            $this->availability->assertHasSeats($trip, $request->seats);
            $this->availability->assertDriverStillEligible($trip);
            $this->availability->assertNoDuplicateBooking($trip, $request->passenger_user_id);

            /*
             * 🔴 And not at a time she already rides with somebody else (BOOK-17, Feature 03 R-3).
             * `assertNoDuplicateBooking` is per trip; this is per time slot, across commutes. A
             * recurring approval skips the overlapping days, a one-day one is refused with
             * `ALREADY_BOOKED` — her request stays open as an application to his waiting list.
             */
            SameTimeBookings::assertNone($trip, $request->passenger_user_id);
        } catch (DomainException $refused) {
            if ($request->isSingleDay()) {
                throw $refused;
            }

            return $refused->errorCode;
        }

        return null;
    }
}
