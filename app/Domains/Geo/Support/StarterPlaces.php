<?php

namespace App\Domains\Geo\Support;

use App\Domains\Geo\Models\StarterPlace;

final class StarterPlaces
{
    public const int LIMIT = 4;

    /**
     * @return list<array{placeId: null, label: string, areaLabel: string|null, lat: float, lng: float, rideCount: null}>
     */
    public static function list(): array
    {
        $arabic = app()->getLocale() !== 'en';

        return StarterPlace::query()
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (StarterPlace $place): array => [
                'placeId' => null,
                'label' => (string) ($arabic && $place->label_ar !== null ? $place->label_ar : $place->label),
                'areaLabel' => $arabic && $place->area_label_ar !== null ? $place->area_label_ar : $place->area_label,
                'lat' => (float) $place->lat,
                'lng' => (float) $place->lng,
                'rideCount' => null,
            ])
            ->values()
            ->all();
    }
}
