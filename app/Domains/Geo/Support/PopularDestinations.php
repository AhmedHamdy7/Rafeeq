<?php

namespace App\Domains\Geo\Support;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Geo\Actions\BuildPopularDestinationsAction;
use App\Domains\Geo\Models\PopularDestination;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\DB;

final class PopularDestinations
{
    public const int LIMIT = 3;

    /**
     * @return list<array{placeId: string|null, label: string, areaLabel: string|null, lat: float, lng: float, rideCount: int|null}>
     */
    public static function forHome(Coordinate $point): array
    {
        $near = self::near($point);

        return $near !== [] ? $near : StarterPlaces::list();
    }

    /**
     * @return list<array{placeId: string, label: string, areaLabel: string|null, lat: float, lng: float, rideCount: int}>
     */
    public static function near(Coordinate $point): array
    {
        $radius = (int) PlatformSetting::value('search.popular_radius_meters', config('rafeeq.search.popular_radius_meters'));
        $cells = Geohash::cover($point, max(1, $radius), BuildPopularDestinationsAction::PRECISION);

        $rows = PopularDestination::query()
            ->join('places', 'places.id', '=', 'popular_destinations.place_id')
            ->whereIn('popular_destinations.origin_geohash', $cells)
            ->groupBy('places.id', 'places.name', 'places.name_ar', 'places.district', 'places.city', 'places.lat', 'places.lng')
            ->orderByRaw('SUM(popular_destinations.ride_count) DESC')
            ->orderBy('places.id')
            ->limit(self::LIMIT)
            ->get([
                'places.id as popular_place_id', 'places.name', 'places.name_ar', 'places.district', 'places.city', 'places.lat', 'places.lng',
                DB::raw('SUM(popular_destinations.ride_count) as ride_count'),
            ]);

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'placeId' => (string) $row->getAttribute('popular_place_id'),
                'label' => (string) (app()->getLocale() === 'en' ? $row->getAttribute('name') : $row->getAttribute('name_ar')),
                'areaLabel' => $row->getAttribute('district') ?? $row->getAttribute('city'),
                'lat' => (float) $row->getAttribute('lat'),
                'lng' => (float) $row->getAttribute('lng'),
                'rideCount' => (int) $row->getAttribute('ride_count'),
            ];
        }

        return $items;
    }
}
