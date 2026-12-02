<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Notification\Support\ChatThreadEvents;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Safety\Support\LiveShares;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\LiveActivities;
use App\Domains\Trip\Support\RideDayNudges;
use Illuminate\Support\Facades\DB;

/**
 * "Sara arrived" — the driver confirming who is actually in the car (decision D18).
 *
 * 🔴 D18 is the most consequential decision in the product, and this class is where it
 * lives. It makes the driver's tap the thing that decides whether a passenger is charged,
 * which the Master Plan (§15.6) states plainly: "one party deciding the other's bill".
 * It was chosen because it is the only method that works — a QR code fails when a phone
 * is flat, GPS fails in a basement car park, and a PIN fails when somebody is running for
 * the car.
 *
 * So the safeguards are not optional extras; they are what makes the decision acceptable,
 * and §15.6 lists them:
 *
 *   1. a 24-hour window for the passenger to say it is wrong — {@see DisputeAttendanceAction}
 *   2. GPS recorded as SUPPORTING evidence, never as proof — below
 *   3. two hours before any money moves (Phase 8)
 *   4. a driver with an unusual dispute rate flagged for review (Phase 13)
 *
 * This class owns 1's precondition and 2. Shipping D18's power without them would be the
 * failure the Master Plan wrote them down to prevent.
 */
final readonly class ConfirmAttendanceAction
{
    /**
     * How close to the agreed meeting point counts as corroboration.
     *
     * Generous on purpose: a phone's fix is routinely out by tens of metres, a gate is a
     * wide thing, and this figure is not deciding anything — it is annotating a record
     * that support may read later. A tight radius would fill the table with "not
     * corroborated" on perfectly honest mornings and make the annotation useless.
     */
    private const int CORROBORATION_RADIUS_METERS = 250;

    public function __construct(
        private GeoQueryEngine $geo,
        private WaitTimerAction $waitTimers,
        private RecordMemberWarningAction $warnings,
        private NotifyNextPickupAction $nextPickup,
    ) {}

    /**
     * The passenger is in the car.
     *
     * @param  Coordinate|null  $at  where the driver's phone says they are, if it offered
     */
    public function present(TripSession $session, Booking $booking, string $confirmedBy, ?Coordinate $at = null): Attendance
    {
        return $this->decide($session, $booking, $this->arrivalStatus($session, $booking), $confirmedBy, $at);
    }

    /**
     * The passenger did not come.
     *
     * 🔴 An explicit act, never inferred. Completion leaves an unconfirmed row `pending`
     * precisely so that a driver who forgot to tap does not mark anybody absent — which
     * means somebody recorded as a no-show was recorded by a person who chose to.
     */
    public function noShow(TripSession $session, Booking $booking, string $confirmedBy): Attendance
    {
        return $this->decide($session, $booking, AttendanceStatus::PassengerNoShow, $confirmedBy);
    }

    private function decide(
        TripSession $session,
        Booking $booking,
        AttendanceStatus $status,
        string $confirmedBy,
        ?Coordinate $at = null,
    ): Attendance {
        /*
         * Only while the run is out on the road. A check-in on a run that has not left is
         * a claim about a car that is still parked, and one on a finished run is a record
         * being edited after the fact — which is exactly what the transition rules on
         * `AttendanceStatus` exist to prevent.
         */
        if (! $session->current_status->isUnderway()) {
            throw DomainException::of(ErrorCode::AttendanceNotConfirmable, fields: [
                'tripStatus' => [strtoupper($session->current_status->value)],
            ]);
        }

        $attendance = Attendance::query()->whereKey($booking->id)->first();

        if ($attendance === null) {
            /*
             * Every confirmed seat gets a row when the run starts, so a missing one means
             * this booking was not on the run when it set off — somebody booked after
             * departure, or the row belongs to another day.
             */
            throw DomainException::of(ErrorCode::AttendanceNotConfirmable, fields: [
                'attendance' => ['MISSING'],
            ]);
        }

        if (! $attendance->status->canTransitionTo($status)) {
            /*
             * 🔒 Already decided. The refusal names what it already says, because the
             * driver's screen may simply be stale — and "already marked present" is a
             * different thing to be told than "that is not allowed".
             */
            throw DomainException::of(ErrorCode::AttendanceNotConfirmable, fields: [
                'currentStatus' => [strtoupper($attendance->status->value)],
            ]);
        }

        if ($status === AttendanceStatus::PassengerNoShow) {
            $this->assertGraceEnded($session, $booking);
        }

        $decided = DB::transaction(function () use ($session, $attendance, $booking, $status, $confirmedBy, $at): Attendance {
            $changes = [
                'status' => $status->value,
                // 'driver', per D18. A column rather than an assumption, because the day
                // a second method is added, every old row still says who decided it.
                'confirmed_by' => 'driver',
                'confirmed_by_user_id' => $confirmedBy,
                'confirmed_at' => now(),
            ];

            if ($status->travelled()) {
                $changes['checked_in_at'] = now();
            }

            if ($at !== null) {
                $confidence = $this->corroborate($booking, $at);

                /*
                 * Corroborated means the position AGREED, not that one was supplied. A
                 * driver checking somebody in from two kilometres away has given us a
                 * reading, and the reading says the opposite of corroboration — recording
                 * that as `true` would put the strongest word in the table on the weakest
                 * evidence in it, and a reviewer scanning the column would read it
                 * backwards.
                 */
                $changes['gps_corroborated'] = $confidence !== null && $confidence > 0;
                $changes['gps_confidence'] = $confidence === null
                    ? null
                    : number_format($confidence, 2, '.', '');
            }

            // Not `fill`: attendance is what triggers billing, so none of these fields is
            // mass-assignable (pitfall #51).
            $attendance->forceFill($changes)->save();
            RideDayNudges::booking($booking);

            if ($status->travelled()) {
                ChatThreadEvents::announce($booking, ChatThreadEvents::PickedUp, $attendance->checked_in_at);
                DB::afterCommit(fn () => ChatThreadEvents::announceRidersIn($booking->fresh()));
            }

            if ($status === AttendanceStatus::PassengerNoShow) {
                LiveShares::endForPassenger((string) $session->getKey(), (string) $booking->passenger_user_id);
                LiveActivities::endBookingLater((string) $booking->getKey());
            }

            LiveActivities::queue((string) $session->scheduled_trip_id);

            /*
             * The same act closes any timer that was running for this passenger — one call
             * from the driver, both records consistent.
             *
             * 🔒 A separate "stop the timer" endpoint would mean the two could disagree,
             * and the disagreement would always land the same way: a timer left running on
             * a passenger who was marked present reads, months later, as somebody the
             * driver abandoned at a gate.
             */
            NavigationStop::query()
                ->where('scheduled_trip_id', $session->scheduled_trip_id)
                ->where('booking_id', $booking->getKey())
                ->where('kind', NavigationStopKind::PassengerPickup->value)
                ->whereNull('reached_at')
                ->update(['reached_at' => now()]);

            $status->travelled()
                ? $this->waitTimers->arrived($session, $booking)
                : $this->waitTimers->departedWithout($session, $booking);

            /*
             * 🔴 A no-show goes on the passenger's reliability record (Feature 03 v5: the monthly
             * review covers "drivers and passengers").
             *
             * Only an explicit one. D18 gives the driver the decision, and the whole reason
             * `CompleteTripAction` leaves an unconfirmed row `pending` is that a driver's silence
             * must not become somebody's absence — so a score built on silence would undo that
             * protection by another route. Somebody marked here was marked by a person who chose
             * to, and {@see ReliabilityLedger::record()} is idempotent on the booking so a retried
             * tap cannot mark her twice.
             */
            /*
             * Her lateness goes on her record too (Feature 03 files X-3: passenger lateness −1).
             * Idempotent on the booking, like the no-show below; the warning she is told about is
             * recorded separately, further down.
             */
            if ($status === AttendanceStatus::Late) {
                ReliabilityLedger::record(
                    $booking->passenger_user_id,
                    ReliabilityEventKind::PassengerLate,
                    booking: $booking,
                    commuteOfferId: $session->scheduledTrip?->commute_offer_id,
                );
            }

            if ($status === AttendanceStatus::PassengerNoShow) {
                ReliabilityLedger::record(
                    $booking->passenger_user_id,
                    ReliabilityEventKind::PassengerNoShow,
                    booking: $booking,
                    commuteOfferId: $session->scheduledTrip?->commute_offer_id,
                );
            }

            /*
             * 🔴 And the escalating counter v5 §239 asks for, which is a different mechanism from
             * the score above and deliberately so: the score is an aggregate that routes to a
             * monthly review, while this is the thing she is actually TOLD — "1st warning", then a
             * fee becomes possible. Recording one without the other would mean either a fee nobody
             * saw coming, or a warning with no cumulative meaning.
             *
             * ⚠️ The lateness warning is recorded here and NOT delivered here. v5 §10 forbids
             * saying anything about lateness during the trip, so it waits for her drop-off — see
             * {@see RecordMemberWarningAction}.
             */
            if ($booking->passenger !== null) {
                $kind = match ($status) {
                    AttendanceStatus::Late => WarningKind::LateBoarding,
                    AttendanceStatus::PassengerNoShow => WarningKind::NoShow,
                    default => null,
                };

                if ($kind !== null) {
                    $this->warnings->record($booking->passenger, $kind, $booking);
                }
            }

            return $attendance;
        });

        /*
         * This pickup is finished either way — collected or recorded absent — so the next woman on
         * the route is told the car is coming to her (Feature 03 files §8). After the commit, never
         * inside it: see NotifyNextPickupAction.
         */
        $this->nextPickup->after($session, $booking);

        return $decided;
    }

    /**
     * Present, or late.
     *
     * 🔴 Derived from the clock rather than asked of the driver. On screen she taps "Sara
     * arrived" — she is not classifying anybody's punctuality, and making her choose would
     * turn a neutral act into a judgement she has no reason to want to make about somebody
     * she sees every morning.
     *
     * Late means the passenger made the run wait: a timer was running for them when they
     * turned up. Until wait timers exist, nothing produces `late`, and that is honest —
     * inventing it from the departure time would mark the whole car late whenever the
     * DRIVER was, which is the opposite of what the value means.
     *
     * Since "I've arrived" starts a timer for every passenger (TRIP-10), the timer alone no longer
     * means she kept anybody waiting: a driver who arrives early waits for her pickup time first.
     * So it is late only once her grace had actually started (TRIP-11).
     */
    private function arrivalStatus(TripSession $session, Booking $booking): AttendanceStatus
    {
        $timer = $this->waitTimers->running($session, $booking->id);

        return $timer === null || ! $timer->graceHasStarted()
            ? AttendanceStatus::Present
            : AttendanceStatus::Late;
    }

    /**
     * How well the driver's position agrees with where they were meant to meet.
     *
     * 🔒 Supporting evidence and nothing more — the Master Plan says so in as many words:
     * "not a condition for confirmation, but recorded for the dispute". A confirmation that
     * REQUIRED a good fix would fail in a basement car park and under a flyover, and the
     * driver would learn to check people in from the street to make it work.
     *
     * Null when there is nothing to compare against: a passenger meeting the driver at the
     * gate has no point of their own, and the run's origin is where the driver already is,
     * so measuring against it would corroborate everything and mean nothing.
     */
    private function corroborate(Booking $booking, Coordinate $at): ?float
    {
        $point = $booking->pickup_point;

        if ($point === null) {
            return null;
        }

        $metres = $this->geo->distanceMeters(
            $at,
            new Coordinate((float) $point->lat, (float) $point->lng),
        )->metres;

        if ($metres > self::CORROBORATION_RADIUS_METERS) {
            // Zero, not null: a reading was taken and it disagrees, which is a different
            // fact from having no reading at all — and the one a dispute turns on.
            return 0.0;
        }

        /*
         * 1.00 at the point itself, falling to 0 at the edge of the radius. A number
         * rather than a flag because a dispute is settled on how strong the evidence was,
         * and "within 250 metres" hides the difference between five metres and two hundred.
         */
        return round(1 - ($metres / self::CORROBORATION_RADIUS_METERS), 2);
    }

    /**
     * TRIP-11, TRIP-16: a no-show needs the driver's GPS-checked arrival at her pickup and the end of
     * her 5 minutes. Without an arrival it goes through support, not a no-show.
     */
    private function assertGraceEnded(TripSession $session, Booking $booking): void
    {
        $timer = $this->waitTimers->latest($session, $booking->id);

        if ($timer === null) {
            throw DomainException::of(ErrorCode::NoArrivalMarked);
        }

        if (! $timer->hasExpired()) {
            throw DomainException::of(ErrorCode::NoShowTooEarly, fields: [
                'expiresAt' => [$timer->expiresAt()->toIso8601String()],
            ]);
        }
    }
}
