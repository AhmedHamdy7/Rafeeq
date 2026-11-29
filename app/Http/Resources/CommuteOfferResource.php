<?php

namespace App\Http\Resources;

use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\CommuteChecklist;
use App\Domains\Commute\Support\FirstTrips;
use App\Domains\Commute\Support\RideRules;
use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Shared\ValueObjects\Distance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A commute as its own driver sees it.
 *
 * The bounding box is absent: it is a search index, not information, and a
 * client that keyed on it would be reading our query plan. The polyline IS
 * included, because the app draws the route it is about to publish.
 *
 * @mixin CommuteOffer
 */
final class CommuteOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => strtoupper($this->status->value),
            'commuteType' => $this->commute_type->value,
            'direction' => $this->direction->value,
            // B3: the Going commute this Return was made from, or the Return made from this Going one.
            ...(SeatPriceView::viewerDrives($request, $this->driver_profile_id)
                ? CommuteLink::forDriver($this->resource)
                : CommuteLink::forPassenger($this->resource)),
            'vehicleId' => $this->vehicle_id,
            'seatsTotal' => $this->seats_total,
            /*
             * The seat price RAFEEQ computed from your route and your car (P-1, PAY-42), and what
             * you keep of it. Read-only, and null on a draft: there is no route length to price
             * until it is published. Each day carries its own frozen price — see `upcomingTrips`.
             */
            'seatPricePiastres' => $this->seat_price_piastres,
            // ⚠️ Deprecated alias of `seatPricePiastres` (DISCOVER-15). Same value.
            'pricePerSeatPiastres' => $this->seat_price_piastres,
            // 🔒 Only to the commute's own driver: this shape is also embedded in a group, which
            // passengers read (P-3, PAY-39).
            'driverSharePiastres' => $this->when(
                SeatPriceView::viewerDrives($request, $this->driver_profile_id),
                fn (): ?int => $this->driver_share_piastres,
            ),
            'currency' => $this->currency,
            // RAFEEQ's limits for every commute, not the driver's (C-1, COM-31). Read-only.
            'maxDetourMinutes' => RouteSettings::maxTripDetourMinutes(),
            'maxWalkMinutes' => Distance::fromMetres(RouteSettings::matchRadiusMeters())->asWalkTime()->minutes,
            'audience' => $this->audience->value,
            'minTrustLevel' => $this->min_trust_level,
            'allowsCustomPickup' => $this->allows_custom_pickup,
            'routePolyline' => $this->resource->drawableRoutePolyline(),
            'routeDistanceMeters' => $this->route_distance_meters,
            'routeDurationSeconds' => $this->route_duration_seconds,
            // Set when the journey matched a corridor the platform has named.
            // Null is normal and not a problem.
            'corridorId' => $this->corridor_id,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'formStep' => $this->form_step,
            'publishedAt' => $this->published_at?->toIso8601String(),
            'pausedAt' => $this->paused_at?->toIso8601String(),
            'intake' => strtoupper(($this->intake ?? CommuteIntake::Open)->value),
            'operation' => strtoupper(($this->operation ?? CommuteOperation::Running)->value),
            'operationReason' => $this->operation_reason?->value,
            'pausedFrom' => $this->paused_from?->toDateString(),
            // C04 · what staff told her, with `by_staff`; null for every other reason.
            'pausedMessage' => $this->paused_message,
            'archivedAt' => $this->archived_at?->toIso8601String(),
            // What still stands between this draft and being publishable.
            'missing' => CommuteChecklist::forReview($this->resource),
            'stepsDone' => $this->stepsDone(),
            'stepsTotal' => 3,
            'locations' => CommuteLocationResource::collection($this->whenLoaded('locations')),
            'schedule' => new CommuteScheduleResource($this->whenLoaded('schedule')),
            'weekdays' => CommuteWeekdayResource::collection($this->whenLoaded('weekdaySchedules')),
            'rules' => $this->resource->relationLoaded('rules') ? RideRules::forOffer($this->resource)->toArray() : null,
            'autoBook' => ['enabled' => (bool) $this->auto_book_enabled],
            'seatsMax' => $this->resource->relationLoaded('vehicle') ? $this->vehicle?->approved_seats : null,
            'firstTrips' => $this->when($this->resource->relationLoaded('schedule'), fn (): array => FirstTrips::for($this->resource)['dates']),
            'firstTripSkipped' => $this->when($this->resource->relationLoaded('schedule'), fn (): ?string => FirstTrips::for($this->resource)['skipped']),
            'upcomingTrips' => ScheduledTripResource::collection($this->whenLoaded('scheduledTrips')),
        ];
    }

    private function stepsDone(): ?int
    {
        if ($this->status !== CommuteOfferStatus::Draft || ! $this->resource->relationLoaded('locations') || ! $this->resource->relationLoaded('schedule')) {
            return null;
        }

        $route = $this->locations->contains('type', CommuteLocationType::Origin) && $this->locations->contains('type', CommuteLocationType::Destination);
        $days = (int) ($this->schedule?->days_mask ?? 0) > 0;
        $seats = (int) $this->seats_total > 0 && $this->vehicle_id !== null;

        return (int) $route + (int) $days + (int) $seats;
    }
}
