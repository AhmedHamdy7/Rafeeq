<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Testing\LocationFreeze;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use App\Domains\Trip\Enums\TripSessionStatus;
use App\Domains\Trip\Events\TripLocationUpdated;
use App\Domains\Trip\Jobs\BroadcastPickupEtas;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\DropoffGeofence;
use App\Domains\Trip\Support\LiveActivities;
use App\Domains\Trip\Support\LiveLocationStore;
use App\Domains\Trip\Support\PickupGeofence;
use App\Domains\Trip\Support\TripSettings;
use App\Domains\Trip\ValueObjects\TripPosition;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Where the car is (Chapter 8's Live Location).
 *
 * 🔴 Pitfall #46 in one sentence: writing a row per ping is 100 inserts a second at scale
 * and the database falls over. So a position does two separate jobs here — it becomes the
 * current position immediately (cache + broadcast, so a passenger's map moves), and it joins
 * a batch that a scheduled command writes down. See {@see LiveLocationStore}.
 *
 * 🔒 And the second reason this class is careful: `trip_locations` is the most
 * privacy-sensitive table in the product. It is a minute-by-minute record of where a real
 * person was, and it exists only because a no-show dispute has no other evidence. That is
 * why the retention date is written on every row as it is created rather than worked out
 * later — a deletion policy that depends on somebody remembering to run it is not a policy.
 */
final readonly class RecordTripLocationAction
{
    private const int EARLY_FIX_MINUTES = 5;

    public function __construct(
        private LiveLocationStore $store,
        private GeoQueryEngine $geo,
    ) {}

    /**
     * @param  array<int, TripPosition>  $reported
     * @return array<int, TripPosition> the points that were accepted
     */
    public function execute(TripSession $session, array $reported): array
    {
        /*
         * Only while the car is out. A position on a run that has not left is a phone sitting
         * on a kitchen table, and one on a finished run is somebody's evening — neither is
         * this trip, and the second is a privacy problem rather than a data problem.
         */
        if (! $session->current_status->isUnderway()) {
            throw DomainException::of(ErrorCode::TripNotStarted, fields: [
                'tripStatus' => [strtoupper($session->current_status->value)],
            ]);
        }

        if (LocationFreeze::active($session->id)) {
            return [];
        }

        $accepted = $this->plausible($session, $reported);

        if ($accepted === []) {
            return [];
        }

        // Newest by the DEVICE's clock, not by arrival order: a batch that came out of a
        // tunnel arrives in whatever order the client queued it.
        usort($accepted, fn (TripPosition $a, TripPosition $b) => $a->recordedAt <=> $b->recordedAt);

        $latest = end($accepted);

        $droppedOff = [];
        $arrived = [];

        $moved = Cache::lock("trip:{$session->id}:location", 10)->block(5, function () use ($session, $accepted, $latest, &$droppedOff, &$arrived): bool {
            $this->store->buffer($session->id, $accepted);

            $droppedOff = DropoffGeofence::reached($session, $accepted);
            $arrived = PickupGeofence::reached($session, $accepted);

            $last = TripSession::query()->whereKey($session->id)->value('last_location_at');

            if ($last !== null && $latest->recordedAt->lessThanOrEqualTo($last)) {
                return false;
            }

            $this->store->putCurrent($session->id, $latest);

            /*
             * `last_location_at` on the session is the GPS-dropout signal, and it is the one
             * thing here that goes to the database on every batch. That is affordable — one
             * indexed update per batch, not per point — and it is what lets a client say "this
             * dot is four minutes old" instead of drawing a car that stopped reporting.
             */
            $session->forceFill([
                'last_location_at' => $latest->recordedAt,
                ...$this->deviation($session, $latest),
            ])->save();

            return true;
        });

        /*
         * Broadcast after the cache is written, so a listener that immediately re-reads gets
         * the position it was just told about rather than the one before it.
         */
        foreach ($droppedOff as $bookingId) {
            $booking = Booking::query()->find($bookingId);

            if ($booking !== null) {
                app(DropOffPassengerAction::class)->execute($session, $booking, (string) $booking->driver_profile_id);
            }
        }

        foreach ($arrived as $arrival) {
            $booking = Booking::query()->find($arrival['bookingId']);

            if ($booking === null) {
                continue;
            }

            try {
                $arrive = app(ArriveAtPickupAction::class);
                $arrive->execute($session->refresh(), $booking, new Coordinate($arrival['at']->lat, $arrival['at']->lng), ArriveAtPickupAction::GPS);
            } catch (DomainException) {
                // Not arrivable from here (already waiting, run state): the tap still works.
            }
        }

        if ($moved) {
            TripLocationUpdated::dispatch($session->id, $latest);
            BroadcastPickupEtas::dispatch((string) $session->id);
            LiveActivities::queue((string) $session->scheduled_trip_id);
        }

        return $accepted;
    }

    /**
     * Which of the reported points are worth keeping.
     *
     * 🔴 Every one of these filters is here because the value came from a device we do not
     * control, over a network, from an app anybody can decompile:
     *
     * - A point from the FUTURE is either a wrong clock or a fabrication, and both would
     *   poison the trail a dispute is read from. A small skew is allowed, because phone
     *   clocks are routinely a few seconds out and rejecting those would throw away honest
     *   data.
     * - A point from before this run could possibly have begun belongs to some earlier
     *   journey. Accepting it would append somebody's yesterday to this morning's evidence.
     *   Bounded by the earliest moment the run could have STARTED — the departure less the
     *   start window — and not by `started_at`, because a phone has usually had a fix for a
     *   few seconds before the driver taps the button, and those points are honest.
     * - A point with a terrible accuracy figure is a phone guessing from cell towers, which
     *   can be kilometres out. The column exists "to filter out the bad points", and drawing
     *   them puts the car in the wrong district on the passenger's map.
     *
     * Filtered rather than refused: a batch of six points where one is bad should deliver
     * five, not fail. A 422 would make the client retry the whole batch forever.
     *
     * @param  array<int, TripPosition>  $reported
     * @return array<int, TripPosition>
     */
    private function plausible(TripSession $session, array $reported): array
    {
        [$floor, $ceiling] = $this->timeBounds($session);

        $worstAccuracy = TripSettings::locationMaxAccuracyMeters();

        $accepted = [];

        foreach ($reported as $position) {
            if ($position->recordedAt->greaterThan($ceiling)) {
                continue;
            }

            if ($position->recordedAt->lessThan($floor)) {
                continue;
            }

            if ($position->accuracyMeters !== null && $position->accuracyMeters > $worstAccuracy) {
                continue;
            }

            $accepted[] = $position;
        }

        return $accepted;
    }

    /**
     * @param  array<int, TripPosition>  $reported
     */
    public function clockSkewed(TripSession $session, array $reported): bool
    {
        if ($reported === []) {
            return false;
        }

        [$floor, $ceiling] = $this->timeBounds($session);

        foreach ($reported as $position) {
            if ($position->recordedAt->betweenIncluded($floor, $ceiling)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    private function timeBounds(TripSession $session): array
    {
        /*
         * The earliest instant this run could have been started at all. Using `started_at`
         * instead looked right and was wrong: a phone that already had a fix reports the
         * reading it took a few seconds before the driver pressed the button, and every one
         * of those would have been thrown away.
         */
        return [
            $session->scheduledTrip->departure_at->copy()->subMinutes(max(TripSettings::startWindowMinutes(), self::EARLY_FIX_MINUTES)),
            now()->addSeconds(TripSettings::locationClockSkewSeconds()),
        ];
    }

    /**
     * Whether this position is far enough off the published route to be worth saying so (screen 39,
     * "Route changed").
     *
     * 🔴 Only while the run is IN PROGRESS. On the way to collect people, being off the direct line
     * is the job — a driver detouring to an approved custom pickup added after the route was
     * published is doing exactly what she agreed to, and flagging her for it would make the alert
     * fire most often on the drivers being most accommodating.
     *
     * 🔴 The FIRST detection is kept and never overwritten, while the distance keeps the WORST
     * reading. Those are the two useful facts: when it started, and how far it went. Overwriting
     * the moment on every ping would answer "when did this begin" with "a second ago", for a
     * diversion that started twenty minutes back.
     *
     * Recording only. No alert is sent and no safety event is written: notifications are Phase 12,
     * the ops queue is Phase 13, and `safety_events` is Phase 11. What exists now is the evidence
     * those three will read, which is the part that cannot be reconstructed afterwards.
     *
     * @return array<string, mixed>
     */
    private function deviation(TripSession $session, TripPosition $latest): array
    {
        if ($session->current_status !== TripSessionStatus::InProgress) {
            return [];
        }

        $polyline = $session->scheduledTrip->commuteOffer->route_polyline;

        if ($polyline === null || ! Polyline::isReadable($polyline)) {
            // No published route to measure against. Silence rather than a guess.
            return [];
        }

        $metres = $this->geo->distanceFromRoute(
            new Route(
                polyline: $polyline,
                distance: Distance::fromMetres($session->scheduledTrip->commuteOffer->route_distance_meters ?? 0),
                durationSeconds: $session->scheduledTrip->commuteOffer->route_duration_seconds ?? 0,
            ),
            new Coordinate($latest->lat, $latest->lng),
        )->metres;

        if ($metres <= TripSettings::deviationThresholdMeters()) {
            return [];
        }

        return [
            'deviation_detected_at' => $session->deviation_detected_at ?? now(),
            'deviation_distance_meters' => max($metres, $session->deviation_distance_meters ?? 0),
        ];
    }

    /**
     * Drops the live position when a run ends.
     *
     * 🔒 Called on completion, because the current position is for a journey in progress and
     * nothing else. Left behind, it would answer "where is the car" with where it was when
     * somebody got out — which is, for most commutes, an office car park at the same time
     * every weekday.
     */
    public function clearCurrent(TripSession $session): void
    {
        $this->store->forgetCurrent($session->id);
    }

    /**
     * The newest position, or null when the run has gone quiet.
     */
    public function current(TripSession $session): ?TripPosition
    {
        return $session->current_status === TripSessionStatus::Completed
            ? null
            : $this->store->current($session->id);
    }
}
