<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Trip\Actions\AutoFinishTripsAction;
use App\Domains\Trip\Enums\TripSessionStatus;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\DriveView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A run in progress, to the driver driving it or a passenger on it.
 *
 * 🔒 What is absent: the GPS trail. `trip_locations` is the most privacy-sensitive table
 * in the product — a minute-by-minute record of where somebody was — and a passenger
 * needs the car's position NOW, not the history of where it has been. The live position
 * arrives over the broadcast channel; the trail exists for disputes and is read by
 * support, not by clients.
 *
 * @mixin TripSession
 */
final class TripSessionResource extends JsonResource
{
    private bool $withDrive = false;

    public function withDrive(): self
    {
        $this->withDrive = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $drive = $this->withDrive ? DriveView::for($this->resource) : null;

        return [
            'stops' => $this->when($drive !== null, fn (): array => self::stops($drive['stops'] ?? [])),
            'endingEarly' => $this->when($drive !== null, fn (): array => self::endingEarly($drive['endingEarly'] ?? [])),
            'nextStop' => $this->when($drive !== null, fn (): ?array => $drive['nextStop'] === null ? null : [
                'id' => (string) $drive['nextStop']['id'],
                'label' => $drive['nextStop']['label'] === null ? null : (string) $drive['nextStop']['label'],
                'shortLabel' => $drive['nextStop']['shortLabel'] === null ? null : (string) $drive['nextStop']['shortLabel'],
                'kind' => (string) $drive['nextStop']['kind'],
                'etaMinutes' => $drive['nextStop']['etaMinutes'] === null ? null : (int) $drive['nextStop']['etaMinutes'],
                'etaLocal' => $drive['nextStop']['etaLocal'] === null ? null : (string) $drive['nextStop']['etaLocal'],
            ]),
            'graceEndsAt' => $this->when($drive !== null, fn (): ?string => $drive['graceEndsAt'] === null ? null : (string) $drive['graceEndsAt']),
            'graceEndsAtLocal' => $this->when($drive !== null, fn (): ?string => $drive['graceEndsAtLocal'] === null ? null : (string) $drive['graceEndsAtLocal']),

            'id' => $this->id,
            'tripId' => $this->scheduled_trip_id,
            'status' => strtoupper($this->current_status->value),

            // When the driver tapped "start", which is not when the car moved.
            'startedAt' => $this->started_at?->toIso8601String(),
            // When it moved. Null until the run is actually under way.
            'departedAt' => $this->departed_at?->toIso8601String(),
            'completedAt' => $this->completed_at?->toIso8601String(),

            'durationSeconds' => $this->duration_seconds,
            /*
             * Null until there are GPS points to measure it from, rather than the route's
             * planned distance — which would present a figure we did not observe as one
             * we did.
             */
            'distanceTravelledMeters' => $this->distance_travelled_meters,

            /*
             * Stated rather than left for the client to work out from the status, because
             * the client would have to hard-code which statuses count — and then disagree
             * with the server the first time one is added.
             */
            'isUnderway' => $this->current_status->isUnderway(),

            /*
             * When the last location point arrived. A client showing a live map needs to
             * know its dot is stale; without this it draws a car that stopped reporting
             * twenty minutes ago as though it were still there.
             */
            'lastLocationAt' => $this->last_location_at?->toIso8601String(),

            /*
             * When a run the driver has not closed would be closed for her, and how many times she
             * has said she is still going (Feature 03 v5's still-driving / auto-finish pair).
             *
             * 🔴 Published so her screen can offer "Still driving" at the right moment instead of
             * guessing from the promised arrival — and so a client never has to re-derive a rule
             * about grace periods that lives in config.
             *
             * ⚠️ `autoFinishCheckAt` in the past does NOT mean the run is about to end. A run is
             * only ever closed automatically when nobody is aboard and nobody is still awaiting a
             * decision; the moment is when we LOOK, not when we close.
             */
            'autoFinishCheckAt' => $this->auto_finish_check_at?->toIso8601String(),
            // Round 3, item 4 of 2026-11-24: the arrival that check counts from, for "{minutes}
            // past your promised / expected arrival ({time})". A Return's is its estimate when it set off.
            'expectedArrivalAt' => $this->departed_at === null
                ? null
                : AutoFinishTripsAction::countsFrom($this->resource->loadMissing('scheduledTrip')->scheduledTrip)?->toIso8601String(),
            'stillDrivingCount' => (int) $this->still_driving_count,

            /*
             * Screen 39, "Route changed". The moment the run FIRST went off its published route,
             * and the furthest it got — when it started and how far it went, which are the two
             * things anybody asking about it wants to know.
             *
             * Null on the overwhelming majority of runs, which is the point: this is an exception
             * report, not a measurement. Checked only while the run is in progress, because on the
             * way to collect people being off the direct line is the job.
             */
            'deviationDetectedAt' => $this->deviation_detected_at?->toIso8601String(),
            'deviationDistanceMeters' => $this->deviation_distance_meters,

            'summary' => $this->summary(),

            'trip' => new ScheduledTripResource($this->whenLoaded('scheduledTrip')),
        ];
    }

    private function summary(): ?array
    {
        if ($this->current_status !== TripSessionStatus::Completed) {
            return null;
        }

        $counts = Booking::query()
            ->where('scheduled_trip_id', $this->scheduled_trip_id)
            ->whereIn('status', [BookingStatus::Completed->value, BookingStatus::EndedEarly->value, BookingStatus::NoShow->value])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $carried = (int) ($counts[BookingStatus::Completed->value] ?? 0) + (int) ($counts[BookingStatus::EndedEarly->value] ?? 0);

        return [
            'carried' => $carried,
            'noShows' => (int) ($counts[BookingStatus::NoShow->value] ?? 0),
            'outcome' => $carried === 0 ? 'no_passengers' : 'completed',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $stops
     * @return list<array{id: string, kind: string, bookingId: string|null, label: string|null, shortLabel: string|null, plannedLocal: string|null, etaLocal: string|null, done: bool, doneAtLocal: string|null}>
     */
    private static function stops(array $stops): array
    {
        $list = [];

        foreach ($stops as $stop) {
            $list[] = [
                'id' => (string) $stop['id'],
                'kind' => (string) $stop['kind'],
                'bookingId' => $stop['bookingId'] === null ? null : (string) $stop['bookingId'],
                'label' => $stop['label'] === null ? null : (string) $stop['label'],
                'shortLabel' => $stop['shortLabel'] === null ? null : (string) $stop['shortLabel'],
                'plannedLocal' => $stop['plannedLocal'] === null ? null : (string) $stop['plannedLocal'],
                'etaLocal' => $stop['etaLocal'] === null ? null : (string) $stop['etaLocal'],
                'done' => (bool) $stop['done'],
                'doneAtLocal' => $stop['doneAtLocal'] === null ? null : (string) $stop['doneAtLocal'],
            ];
        }

        return $list;
    }

    /**
     * @param  list<array<string, mixed>>  $riders
     * @return list<array{bookingId: string, firstName: string|null, nextSafeStop: array{label: string|null, etaMinutes: int|null, lat: float, lng: float}|null, pricePiastres: int, navigateUrl: string|null}>
     */
    private static function endingEarly(array $riders): array
    {
        $list = [];

        foreach ($riders as $rider) {
            $stop = $rider['nextSafeStop'];

            $list[] = [
                'bookingId' => (string) $rider['bookingId'],
                'firstName' => $rider['firstName'] === null ? null : (string) $rider['firstName'],
                'nextSafeStop' => $stop === null ? null : [
                    'label' => $stop['label'] === null ? null : (string) $stop['label'],
                    'etaMinutes' => $stop['etaMinutes'] === null ? null : (int) $stop['etaMinutes'],
                    'lat' => (float) $stop['lat'],
                    'lng' => (float) $stop['lng'],
                ],
                'pricePiastres' => (int) $rider['pricePiastres'],
                'navigateUrl' => $rider['navigateUrl'] === null ? null : (string) $rider['navigateUrl'],
            ];
        }

        return $list;
    }
}
