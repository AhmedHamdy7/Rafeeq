<?php

namespace App\Domains\Matching\Actions;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Geo\Support\NearPlace;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\DemandPoint;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\DB;

final readonly class RefreshDemandPointsAction
{
    public const int ORIGIN_CELL = 7;

    public const int DEST_CELL = 5;

    public function execute(): int
    {
        $groups = [];

        CommuteDemand::query()
            ->where('status', CommuteDemandStatus::Active->value)
            ->where(fn ($query) => $query->whereNull('direction')->orWhere('direction', '!=', CommuteDirection::Return->value))
            ->orderBy('id')
            ->select(['id', 'origin_lat', 'origin_lng', 'dest_lat', 'dest_lng'])
            ->chunkById(500, function ($demands) use (&$groups): void {
                foreach ($demands as $demand) {
                    $placeId = NearPlace::id($demand->origin_lat, $demand->origin_lng);

                    if ($placeId === null) {
                        continue;
                    }

                    $dest = new Coordinate((float) $demand->dest_lat, (float) $demand->dest_lng);
                    $key = $placeId.'|'.Geohash::encode($dest, self::DEST_CELL);
                    $groups[$key] ??= ['place_id' => $placeId, 'dest_geohash' => Geohash::encode($dest, self::DEST_CELL), 'riders' => 0, 'lat_sum' => 0.0, 'lng_sum' => 0.0];
                    $groups[$key]['riders']++;
                    $groups[$key]['lat_sum'] += $dest->lat;
                    $groups[$key]['lng_sum'] += $dest->lng;
                }
            });

        $places = Place::query()->whereKey(array_unique(array_column($groups, 'place_id')))->get(['id', 'lat', 'lng'])->keyBy('id');
        $now = now();
        $rows = [];

        foreach ($groups as $group) {
            $place = $places->get($group['place_id']);

            if ($place === null) {
                continue;
            }

            $rows[] = [
                'origin_geohash' => Geohash::encode(new Coordinate((float) $place->lat, (float) $place->lng), self::ORIGIN_CELL),
                'place_id' => $group['place_id'],
                'lat' => (float) $place->lat,
                'lng' => (float) $place->lng,
                'dest_geohash' => $group['dest_geohash'],
                'dest_lat' => $group['lat_sum'] / $group['riders'],
                'dest_lng' => $group['lng_sum'] / $group['riders'],
                'riders' => $group['riders'],
                'refreshed_at' => $now,
            ];
        }

        DB::transaction(function () use ($rows): void {
            DemandPoint::query()->delete();

            foreach (array_chunk($rows, 200) as $chunk) {
                DemandPoint::query()->insert($chunk);
            }
        });

        return count($rows);
    }
}
