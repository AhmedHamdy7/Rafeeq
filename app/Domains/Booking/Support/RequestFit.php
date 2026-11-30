<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Shared\ValueObjects\Coordinate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class RequestFit
{
    public const int AT_STOP_METRES = 50;

    public static function level(CommuteOffer $offer, Coordinate $pickup, Coordinate $dropoff): FitLevel
    {
        $stops = $offer->locations;

        return self::stopNear($stops, $pickup, [CommuteLocationType::Origin, CommuteLocationType::Pickup]) !== null
            && self::stopNear($stops, $dropoff, [CommuteLocationType::Dropoff, CommuteLocationType::Destination]) !== null
            ? FitLevel::Fits
            : FitLevel::Costs;
    }

    /**
     * @param  Collection<int, CommuteLocation>  $stops
     * @param  list<CommuteLocationType>  $types
     */
    public static function stopNear(Collection $stops, Coordinate $point, array $types): ?CommuteLocation
    {
        return $stops->first(fn (CommuteLocation $stop): bool => in_array($stop->type, $types, true)
            && Haversine::between($point, new Coordinate((float) $stop->lat, (float) $stop->lng))->metres <= self::AT_STOP_METRES);
    }

    /**
     * @param  array<string, mixed>|null  $impact
     * @return array{level: string, pickupIsYourStop: bool, stopLabel: ?string, calculating: bool, addedMinutes: ?int, arrivesOnTime: ?bool, projectedArrivalLocal: ?string, lateMinutes: ?int, leg: string, dropoffLabel: ?string, stillLeaveAtLocal: ?string}
     */
    public static function card(FitLevel $level, ?CommuteLocation $pickupStop, ?string $pickupLabel, ?string $dropoffLabel, CommuteDirection $direction, ?array $impact, ?string $leaveAtLocal, bool $calculating = false): array
    {
        $projected = $impact['projectedArrivalLocal'] ?? null;
        $promised = $impact['promisedArrivalLocal'] ?? null;
        $late = 0;

        if ($direction === CommuteDirection::Going && $projected !== null && $promised !== null) {
            $late = (int) max(0, (int) ceil(CarbonImmutable::parse((string) $promised)->diffInMinutes(CarbonImmutable::parse((string) $projected), false)));
        }
        $added = match (true) {
            $level === FitLevel::Fits => 0,
            $calculating => null,
            default => (int) ($impact['addedMinutes'] ?? 0),
        };

        return [
            'level' => $level->value,
            'pickupIsYourStop' => $pickupStop !== null,
            'stopLabel' => $pickupStop?->address ?? $pickupLabel,
            'calculating' => $calculating,
            'addedMinutes' => $added,
            'arrivesOnTime' => $calculating ? null : $late === 0,
            'projectedArrivalLocal' => $projected === null ? null : substr((string) $projected, 11, 5),
            'lateMinutes' => $calculating ? null : $late,
            'leg' => $direction === CommuteDirection::Return ? 'return' : 'going',
            'dropoffLabel' => $direction === CommuteDirection::Return ? $dropoffLabel : null,
            'stillLeaveAtLocal' => $direction === CommuteDirection::Return ? $leaveAtLocal : null,
        ];
    }
}
