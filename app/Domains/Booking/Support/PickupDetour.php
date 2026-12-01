<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\DetourTier;
use App\Domains\Booking\Enums\PickupPointRequestStatus;
use App\Domains\Booking\Models\PickupPointRequest;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\DrawableRoad;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Geo\Support\RouteLookups;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;

/**
 * 🔴 What one extra stop actually costs the driver.
 *
 * The two numbers this produces, `added_minutes` and `added_km`, are the ones the
 * migration marks "computed by us, never claimed by the requester" — and the ones
 * whole-trip detour cap (C-1, COM-31) is checked against. A passenger who could
 * supply them would be deciding how far out of their way the driver goes.
 *
 * The comparison is against the commute's route **as published**, including the
 * pickups the driver already agreed to. Comparing against a bare origin-to-
 * destination line instead would be worse than useless: a commute that already
 * detours for two existing passengers would make a third stop look like it SAVES
 * time, because the line it was measured against was never the journey.
 *
 * One route call, not one per candidate (pitfall #16). The published route was
 * paid for at publish time and is reused from the database; the single call here
 * asks the one question that cannot be answered from it — what the journey becomes
 * with the new stop in it.
 */
final readonly class PickupDetour
{
    private function __construct(
        public float $addedMinutes,
        public float $addedKm,
        /**
         * What the WHOLE run costs in detour if this proposal is approved — the driver's
         * own stops, every custom pickup already agreed to, and this one.
         *
         * Screen 29 shows exactly this: "Your limit is 10 min detour. This request keeps
         * you at +8 min total for the run."
         */
        public float $runTotalMinutes,
        public int $pointMeters = 0,
        public ?string $polyline = null,
    ) {}

    public static function measure(GeoQueryEngine $geo, CommuteOffer $offer, Coordinate $proposed): self
    {
        return self::measureAll($geo, $offer, [$proposed]);
    }

    /**
     * The same measurement for several new stops at once, in the order given.
     *
     * 🔴 Needed because a seat request now proposes TWO points — a pickup and a drop-off (Feature
     * 03 v5 §2) — and measuring them one at a time would understate the cost exactly the way
     * `assertWithin` already describes: each half passes a ten-minute check on its own while the
     * pair together puts the driver well past the limit she agreed to.
     *
     * @param  array<int, Coordinate>  $proposed  the new stops, in the order the passenger reaches them
     */
    public static function measureAll(GeoQueryEngine $geo, CommuteOffer $offer, array $proposed): self
    {
        $published = self::publishedRoute($offer);

        $origin = self::pointOf($offer, CommuteLocationType::Origin);
        $destination = self::pointOf($offer, CommuteLocationType::Destination);

        /*
         * Item 51 (2026-11-23): measured on the same stops the app draws. The run is the driver's
         * start to his end; his suggested points are not stops, so the baseline is that road and the
         * proposal adds only her points, in road order (a pickup still before its own drop-off).
         */
        $withStop = $geo->routeBetween($origin, $destination, self::inRoadOrder($geo, $origin, $destination, $proposed));

        $baseline = $geo->routeBetween($origin, $destination);

        /*
         * Never negative. A straight-line engine, and a real provider recomputing
         * a route on live traffic, can both hand back a journey that is nominally
         * quicker with the stop in it. Reporting that as a negative detour would
         * mean a passenger's request appears to give the driver time back, which
         * is not a claim this system should ever make on the strength of an
         * estimate.
         */
        $addedMinutes = round(max(0, $withStop->durationSeconds - $baseline->durationSeconds) / 60, 1);

        $addedKm = round(max(0, $withStop->distance->metres - $baseline->distance->metres) / 1000, 2);

        return new self(
            addedMinutes: $addedMinutes,
            addedKm: $addedKm,
            runTotalMinutes: round(self::runTotalFor($geo, $offer) + $addedMinutes, 1),
            pointMeters: self::farthestFromRoute($geo, $published, $proposed),
            polyline: DrawableRoad::of($withStop),
        );
    }

    /**
     * What the run already costs in detour, before this proposal.
     *
     * Two parts, and both are needed:
     *
     *   - the driver's OWN stops, as the difference between the route they published and
     *     a straight run from origin to destination
     *   - every custom pickup already approved, which does NOT appear in the published
     *     route (an approval writes the point onto bookings, it does not republish the
     *     commute) and so would otherwise be invisible to this sum
     */
    public static function runTotalFor(GeoQueryEngine $geo, CommuteOffer $offer): float
    {
        $published = self::publishedRoute($offer);

        $direct = $geo->routeBetween(
            self::pointOf($offer, CommuteLocationType::Origin),
            self::pointOf($offer, CommuteLocationType::Destination),
        );

        $ownStops = max(0, $published->durationSeconds - $direct->durationSeconds) / 60;

        return round($ownStops + self::approvedCustomPickupMinutes($offer), 1);
    }

    public function assertWithin(): void
    {
        if (! $this->isWithin()) {
            throw DomainException::of(ErrorCode::PickupDetourTooLong, fields: [
                'addedMinutes' => [(string) $this->addedMinutes],
                'runTotalMinutes' => [(string) $this->runTotalMinutes],
                'maxDetourMinutes' => [(string) RouteSettings::maxTripDetourMinutes()],
                'pointMeters' => [(string) $this->pointMeters],
                'maxPointMeters' => [(string) RouteSettings::farRadiusMeters()],
            ]);
        }
    }

    public function isWithin(): bool
    {
        return $this->tier() !== null;
    }

    public function tier(): ?DetourTier
    {
        return DetourTier::for($this->pointMeters, $this->addedMinutes, $this->runTotalMinutes);
    }

    public function extraMinutes(): int
    {
        return (int) ceil($this->addedMinutes);
    }

    /** @param  array<int, Coordinate>  $points */
    private static function farthestFromRoute(GeoQueryEngine $geo, Route $route, array $points): int
    {
        $farthest = 0;

        foreach ($points as $point) {
            $farthest = max($farthest, $geo->distanceFromRoute($route, $point)->metres);
        }

        return $farthest;
    }

    /**
     * The custom pickups this commute has already agreed to, in minutes.
     *
     * Reached through both keys the row can carry — a seat request or a group membership —
     * because a query following only `seat_request_id` would miss every existing member's
     * approved point and undercount the run.
     */
    private static function approvedCustomPickupMinutes(CommuteOffer $offer): float
    {
        return app(RouteLookups::class)->remember('approved-pickup-minutes:'.$offer->id, fn (): float => self::loadApprovedCustomPickupMinutes($offer));
    }

    private static function loadApprovedCustomPickupMinutes(CommuteOffer $offer): float
    {
        $seatRequests = SeatRequest::query()
            ->where('commute_offer_id', $offer->id)
            ->select('id');

        $members = GroupMember::query()
            ->whereIn('commute_group_id', CommuteGroup::query()
                ->where('commute_offer_id', $offer->id)
                ->select('id'))
            ->select('id');

        return (float) PickupPointRequest::query()
            ->where('status', PickupPointRequestStatus::Approved->value)
            ->where(fn ($query) => $query
                ->whereIn('seat_request_id', $seatRequests)
                ->orWhereIn('group_member_id', $members))
            ->sum('added_minutes');
    }

    /**
     * The route as published. A commute with no stored route has not been
     * published, so there is nothing to measure a detour against — and a published
     * commute always has one.
     */
    private static function publishedRoute(CommuteOffer $offer): Route
    {
        // An unreadable stored route is treated like no route: a refusal, never a 500.
        if ($offer->route_polyline === null || ! Polyline::isReadable($offer->route_polyline)) {
            throw DomainException::of(ErrorCode::PickupNotOnCommute);
        }

        return new Route(
            polyline: $offer->route_polyline,
            distance: Distance::fromMetres((int) $offer->route_distance_meters),
            durationSeconds: (int) $offer->route_duration_seconds,
        );
    }

    /**
     * The stops in the order a driver would reach them.
     *
     * Measured against the bare origin-to-destination line rather than against the route with the
     * stops in it, which would be circular — the thing being ordered would decide the order it was
     * ordered by.
     *
     * @param  array<int, Coordinate>  $via
     * @return array<int, Coordinate>
     */
    private static function inRoadOrder(
        GeoQueryEngine $geo,
        Coordinate $origin,
        Coordinate $destination,
        array $via,
    ): array {
        if (count($via) < 2) {
            return $via;
        }

        $spine = $geo->routeBetween($origin, $destination);

        $withProgress = [];

        foreach ($via as $index => $point) {
            $withProgress[] = [
                'point' => $point,
                'progress' => $geo->progressAlongRoute($spine, $point),
                // A stable tiebreak, so two stops at the same place on the road do not swap between
                // measurements and make the same request cost a different amount twice.
                'index' => $index,
            ];
        }

        usort($withProgress, fn (array $a, array $b): int => $a['progress'] === $b['progress']
            ? $a['index'] <=> $b['index']
            : $a['progress'] <=> $b['progress']);

        return array_map(fn (array $row): Coordinate => $row['point'], $withProgress);
    }

    private static function pointOf(CommuteOffer $offer, CommuteLocationType $type): Coordinate
    {
        $location = $offer->locations->firstWhere('type', $type);

        if ($location === null) {
            throw DomainException::of(ErrorCode::PickupNotOnCommute);
        }

        return new Coordinate((float) $location->lat, (float) $location->lng);
    }
}
