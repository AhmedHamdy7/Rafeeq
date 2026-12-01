<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Enums\WaitTimerOutcome;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Models\TripWaitTimer;
use App\Domains\Trip\Support\DriverArrivalNotice;
use App\Domains\Trip\Support\LiveActivities;
use App\Domains\Trip\Support\RideDaySettings;
use App\Domains\Trip\Support\TripPlan;
use App\Domains\Trip\Support\TripSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Sara isn't at Point 90 yet — start the 5-minute wait timer" (screen 41).
 *
 * 🔴 What this actually is: a small clock that turns an argument into a record. A passenger
 * who is two minutes away is not a no-show, and a driver who waits for everybody is late
 * for four other people. Before there was a timer, that tension was settled in the moment by
 * whoever felt strongest about it, and afterwards there was nothing to look at — the
 * passenger said she waited, the driver said she didn't, and support had two accounts and no
 * facts.
 *
 * So the timer exists to be evidence rather than to enforce. It never leaves on its own and
 * it never marks anybody absent: the driver still decides, and the record says how long she
 * actually gave.
 *
 * 🔒 Which is why `driver_left` exists separately from `no_show`. A driver may always
 * depart — she cannot be held hostage by somebody who is not coming — but departing after
 * ninety seconds of a five-minute grace is a different morning from departing after the
 * grace ran out, and the passenger marked absent is entitled to have that difference
 * recorded rather than flattened.
 */
final readonly class WaitTimerAction
{
    /**
     * Start waiting for one passenger.
     *
     * Called only by {@see ArriveAtPickupAction}, once the driver's arrival at THIS passenger's
     * pickup has been checked by GPS (TRIP-10): the arrival and the moment her grace starts are
     * written on the timer, because the lateness and no-show fees are read off them.
     */
    public function start(
        TripSession $session,
        Booking $booking,
        ?CarbonImmutable $arrivedAt = null,
        ?int $arrivalDistanceMeters = null,
        ?CarbonImmutable $graceStartsAt = null,
        ?string $arrivalSource = null,
    ): TripWaitTimer {
        $this->assertUnderway($session);

        if ($this->running($session, $booking->id) !== null) {
            throw DomainException::of(ErrorCode::WaitTimerAlreadyRunning);
        }

        $timer = new TripWaitTimer;

        $timer->fill([
            'trip_session_id' => $session->id,
            'booking_id' => $booking->id,
            'started_at' => now(),
            /*
             * Copied onto the row rather than read from settings when the timer is later
             * examined. The grace is a policy number the dashboard can change, and a
             * dispute about this morning has to be settled against the promise that was
             * in force this morning — not against whatever the number became afterwards.
             */
            'grace_seconds' => TripSettings::waitGraceSeconds(),
            'arrived_at' => $arrivedAt,
            'arrival_distance_meters' => $arrivalDistanceMeters,
            'grace_starts_at' => $graceStartsAt,
        ]);

        $timer->arrival_source = $arrivalSource;

        /*
         * Set rather than left to the column default. The database would store 0 either
         * way, but the model handed straight back to the response would carry null — and
         * the driver's screen would render "waiting 5:00 + null".
         */
        $timer->extended_seconds = 0;

        $timer->save();

        /*
         * The GPS-checked "I've arrived" at her pickup (TRIP-10, via ArriveAtPickupAction) is what
         * starts this, so this is the moment to tell her (Feature 03 files §8: "Driver arrived") —
         * through the one method that says it, at most once.
         */
        DriverArrivalNotice::send($session, $booking);

        LiveActivities::queue((string) $session->scheduled_trip_id);

        return $timer;
    }

    /**
     * She came. Closed by the check-in, not by its own endpoint.
     */
    public function extend(TripSession $session, Booking $booking): TripWaitTimer
    {
        $this->assertUnderway($session);

        return DB::transaction(function () use ($session, $booking): TripWaitTimer {
            $timer = TripWaitTimer::query()
                ->where('trip_session_id', $session->id)
                ->where('booking_id', $booking->id)
                ->whereNull('outcome')
                ->latest('started_at')
                ->lockForUpdate()
                ->first() ?? throw DomainException::of(ErrorCode::NoArrivalMarked);

            if ((int) $timer->extended_seconds > 0 || $timer->extended_at !== null) {
                throw DomainException::of(ErrorCode::WaitAlreadyExtended, fields: [
                    'expiresAt' => [$timer->expiresAt()->toIso8601String()],
                ]);
            }

            $timer->extended_seconds = RideDaySettings::waitExtendSeconds();
            $timer->extended_at = now();
            $timer->save();

            TripPlan::bump((string) $session->scheduled_trip_id);

            return $timer;
        });
    }

    public function arrived(TripSession $session, Booking $booking): ?TripWaitTimer
    {
        return $this->close($session, $booking, WaitTimerOutcome::Arrived);
    }

    /**
     * The driver is leaving without this passenger.
     *
     * 🔴 The outcome is decided by the CLOCK, not by what the driver says it is. If the
     * grace had run out it is a no-show; if it had not, the record says the driver left
     * early. Letting the caller choose would make the one fact a dispute turns on the
     * choice of the party being disputed.
     */
    public function departedWithout(TripSession $session, Booking $booking): ?TripWaitTimer
    {
        $timer = $this->running($session, $booking->id);

        if ($timer === null) {
            return null;
        }

        return $this->close(
            $session,
            $booking,
            $timer->hasExpired() ? WaitTimerOutcome::NoShow : WaitTimerOutcome::DriverLeft,
        );
    }

    /**
     * The timer still counting for this passenger, if there is one.
     */
    public function latest(TripSession $session, string $bookingId): ?TripWaitTimer
    {
        return TripWaitTimer::query()
            ->where('trip_session_id', $session->id)
            ->where('booking_id', $bookingId)
            ->latest('started_at')
            ->first();
    }

    public function running(TripSession $session, string $bookingId): ?TripWaitTimer
    {
        return TripWaitTimer::query()
            ->where('trip_session_id', $session->id)
            ->where('booking_id', $bookingId)
            ->whereNull('outcome')
            ->latest('started_at')
            ->first();
    }

    private function close(TripSession $session, Booking $booking, WaitTimerOutcome $outcome): ?TripWaitTimer
    {
        $timer = $this->running($session, $booking->id);

        if ($timer === null) {
            // Nothing was waiting, which is the ordinary case: most passengers are at the
            // gate and no timer is ever started for them.
            return null;
        }

        return DB::transaction(function () use ($timer, $outcome): TripWaitTimer {
            $timer->forceFill(['outcome' => $outcome->value])->save();

            return $timer;
        });
    }

    private function assertUnderway(TripSession $session): void
    {
        if (! $session->current_status->isUnderway()) {
            throw DomainException::of(ErrorCode::AttendanceNotConfirmable, fields: [
                'tripStatus' => [strtoupper($session->current_status->value)],
            ]);
        }
    }
}
