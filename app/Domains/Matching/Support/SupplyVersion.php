<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\Cache;

final class SupplyVersion
{
    public const int PRECISION = 5;

    public static function of(Coordinate $origin): int
    {
        return (int) Cache::get(self::key(Geohash::encode($origin, self::PRECISION)), 0);
    }

    public static function bumpCommute(string $commuteId): void
    {
        $cell = Cache::remember("commute-origin-cell:{$commuteId}", 86_400, function () use ($commuteId): ?string {
            $origin = CommuteLocation::query()
                ->where('commute_offer_id', $commuteId)
                ->where('type', CommuteLocationType::Origin->value)
                ->first(['lat', 'lng']);

            return $origin === null ? null : Geohash::encode(new Coordinate((float) $origin->lat, (float) $origin->lng), self::PRECISION);
        });

        if ($cell === null) {
            return;
        }

        Cache::add(self::key($cell), 0, 86_400 * 30);
        Cache::increment(self::key($cell));
    }

    public static function register(): void
    {
        CommuteOffer::saved(function (CommuteOffer $offer): void {
            if ($offer->wasRecentlyCreated || $offer->wasChanged(['status', 'intake', 'operation', 'seats_total', 'audience'])) {
                self::bumpCommute((string) $offer->id);
            }
        });

        CommuteLocation::saved(function (CommuteLocation $location): void {
            if ($location->type === CommuteLocationType::Origin) {
                Cache::forget("commute-origin-cell:{$location->commute_offer_id}");
            }

            self::bumpCommute((string) $location->commute_offer_id);
        });

        ScheduledTrip::saved(function (ScheduledTrip $trip): void {
            if ($trip->wasChanged(['seats_taken', 'seats_total', 'status'])) {
                self::bumpCommute((string) $trip->commute_offer_id);
            }
        });
    }

    private static function key(string $cell): string
    {
        return "supply-version:{$cell}";
    }
}
