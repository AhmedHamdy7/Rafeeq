<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\CommuteChecklist;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Geo\Actions\MatchCorridorAction;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Models\Corridor;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Matching\Jobs\NotifyMatchingDemands;
use App\Domains\Payment\Support\DriverCommission;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use Illuminate\Support\Facades\DB;

/**
 * Publishing: the moment a draft becomes something passengers can find and book
 * (Chapter 4's Review step).
 *
 * Three things happen here and nowhere else.
 *
 * **The route is computed once.** A draft is edited repeatedly, and asking a
 * routing provider on every edit would bill for journeys nobody published.
 * Publishing is the single point where the road is worth paying for.
 *
 * **The bounding box is written.** This is what the search index filters on, and
 * it is built from every point of the route plus a margin — an offer outside its
 * own box is invisible to a passenger standing next to it, and no later stage
 * can recover from that.
 *
 * **The first trips are generated.** Passengers book days, never recurrence
 * rules, so until trips exist there is nothing to book.
 */
final readonly class PublishCommuteOfferAction
{
    public function __construct(
        private GeoQueryEngine $geo,
        private MatchCorridorAction $matchCorridor,
        private GenerateScheduledTripsAction $generateTrips,
    ) {}

    public function execute(CommuteOffer $offer): CommuteOffer
    {
        $offer->load(['locations', 'schedule', 'vehicle', 'driverProfile']);
        $linked = $this->linkedReturnToPublish($offer);

        if (self::awaitsVerification($offer->driverProfile)) {
            return DB::transaction(function () use ($offer, $linked): CommuteOffer {
                $this->awaitVerification($offer);

                if ($linked !== null) {
                    $this->awaitVerification($linked);
                }

                return $offer;
            });
        }

        $routes = [$this->prepare($offer)];

        if ($linked !== null) {
            $routes[] = $this->prepare($linked);
        }

        return DB::transaction(function () use ($offer, $linked, $routes): CommuteOffer {
            $this->apply($offer, $routes[0]);

            if ($linked !== null) {
                $this->apply($linked, $routes[1]);
            }

            return $offer->load(['locations', 'schedule', 'scheduledTrips']);
        });
    }

    public static function awaitsVerification(?DriverProfile $profile): bool
    {
        return in_array($profile?->status, [DriverProfileStatus::Draft, DriverProfileStatus::PendingReview], true);
    }

    private function linkedReturnToPublish(CommuteOffer $offer): ?CommuteOffer
    {
        $linked = $offer->isReturn() ? null : $offer->returnCommute()->first();

        if ($linked === null || ! in_array($linked->status, [CommuteOfferStatus::Draft, CommuteOfferStatus::AwaitingVerification], true)) {
            return null;
        }

        $linked->load(['locations', 'schedule', 'vehicle', 'driverProfile']);

        return CommuteChecklist::missingFor($linked) === [] ? $linked : null;
    }

    private function prepare(CommuteOffer $offer): Route
    {
        CommuteState::assertCanTransitionTo($offer, CommuteOfferStatus::Active);

        $missing = CommuteChecklist::missingFor($offer);

        if ($missing !== []) {
            throw DomainException::of(ErrorCode::CommuteIncomplete, fields: ['missing' => $missing]);
        }

        CommuteGuards::assertDriverMayUseAudience((string) $offer->driver_profile_id, $offer->audience);
        CommuteGuards::assertOfferFitsCarAc($offer, $offer->vehicle);

        // Re-checked at publish, not only at creation: a draft can sit for weeks,
        // and a licence or a vehicle approval can lapse in between.
        CreateCommuteOfferAction::assertDriverMayPublish($offer->driverProfile);
        DriverCommission::assertNotOverdue($offer->driver_profile_id);
        CreateCommuteOfferAction::usableVehicle($offer->driverProfile, $offer->vehicle_id);
        // C-3: a car without approved seats cannot publish, and no day may offer more than them.
        CreateCommuteOfferAction::assertCommuteFitsVehicle($offer, $offer->vehicle);

        return $this->computeRoute($offer);
    }

    private function apply(CommuteOffer $offer, Route $route): void
    {
        CommuteGuards::assertNoOverlap($offer);

        $box = $route->boundingBox(
            Distance::fromMetres((int) config('rafeeq.geo.search_margin_metres'))
        );

        $offer->forceFill([
            'seats_total' => $offer->seats_total ?? $offer->vehicle->approved_seats,
            'status' => CommuteOfferStatus::Active->value,
            'published_at' => now(),
            'intake' => CommuteIntake::Open->value,
            'operation' => CommuteOperation::Running->value,
            'operation_reason' => null,
            'paused_from' => null,
            'paused_at' => null,
            'paused_message' => null,
            'route_polyline' => $route->polyline,
            'route_distance_meters' => $route->distance->metres,
            'route_duration_seconds' => $route->durationSeconds,
            'route_fetched_at' => $route->isFallback ? null : ($route->fetchedAt ?? now()),
            'corridor_id' => $this->corridorFor($offer)?->id,
            ...$box->toColumns(),
        ])->save();

        $this->generateTrips->execute($offer->refresh());

        /*
         * Chapter 5: a passenger who saved a request is told when a matching
         * commute appears. Dispatched after the transaction commits, not
         * inside it — a job that starts before the offer is visible to other
         * connections would find nothing, and one that runs after a rollback
         * would notify people about a commute that was never published.
         */
        $offerId = $offer->id;
        DB::afterCommit(fn () => NotifyMatchingDemands::dispatch($offerId));
    }

    private function awaitVerification(CommuteOffer $offer): void
    {
        if ($offer->status === CommuteOfferStatus::AwaitingVerification) {
            return;
        }

        CommuteState::assertCanTransitionTo($offer, CommuteOfferStatus::AwaitingVerification);

        $missing = array_values(array_diff(CommuteChecklist::missingFor($offer), ['vehicle']));

        if ($missing !== []) {
            throw DomainException::of(ErrorCode::CommuteIncomplete, fields: ['missing' => $missing]);
        }

        CommuteGuards::assertDriverMayUseAudience((string) $offer->driver_profile_id, $offer->audience);

        $offer->forceFill(['status' => CommuteOfferStatus::AwaitingVerification->value])->save();
    }

    /**
     * Item 51 (2026-11-23): the road is the driver's start to his end, as the app draws it. His
     * suggested points are places a passenger may choose, not stops, so they are not routed
     * through; the price (route km), the matching corridor and the detour baseline all read this.
     */
    private function computeRoute(CommuteOffer $offer): Route
    {
        return $this->geo->routeBetween(
            $this->pointOf($offer, CommuteLocationType::Origin),
            $this->pointOf($offer, CommuteLocationType::Destination),
        );
    }

    /**
     * Attaching a corridor is best-effort: a journey nobody has named a corridor
     * for is still a perfectly good commute, so a miss must never block
     * publishing.
     */
    private function corridorFor(CommuteOffer $offer): ?Corridor
    {
        return $this->matchCorridor->execute(
            origin: $this->pointOf($offer, CommuteLocationType::Origin),
            destination: $this->pointOf($offer, CommuteLocationType::Destination),
            departureTime: $offer->schedule->departure_time,
            daysMask: $offer->schedule->days_mask,
        );
    }

    private function pointOf(CommuteOffer $offer, CommuteLocationType $type): Coordinate
    {
        $location = $offer->locations->firstWhere('type', $type);

        return new Coordinate((float) $location->lat, (float) $location->lng);
    }
}
