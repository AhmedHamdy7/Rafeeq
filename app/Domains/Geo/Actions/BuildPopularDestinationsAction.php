<?php

namespace App\Domains\Geo\Actions;

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Geo\Models\PopularDestination;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\DB;

final readonly class BuildPopularDestinationsAction
{
    public const int PRECISION = 6;

    public function execute(): int
    {
        $rows = DB::table('commute_offers')
            ->join('commute_locations as origins', fn ($join) => $join
                ->on('origins.commute_offer_id', '=', 'commute_offers.id')
                ->where('origins.type', CommuteLocationType::Origin->value))
            ->join('commute_locations as destinations', fn ($join) => $join
                ->on('destinations.commute_offer_id', '=', 'commute_offers.id')
                ->where('destinations.type', CommuteLocationType::Destination->value))
            ->where('commute_offers.status', CommuteOfferStatus::Active->value)
            ->whereNotNull('destinations.place_id')
            ->get(['origins.lat', 'origins.lng', 'destinations.place_id']);

        $counts = [];

        foreach ($rows as $row) {
            $cell = Geohash::encode(new Coordinate((float) $row->lat, (float) $row->lng), self::PRECISION);
            $key = $cell.'|'.$row->place_id;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $now = now();
        $upserts = [];

        foreach ($counts as $key => $count) {
            [$cell, $placeId] = explode('|', $key, 2);
            $upserts[] = ['origin_geohash' => $cell, 'place_id' => $placeId, 'ride_count' => $count, 'refreshed_at' => $now];
        }

        DB::transaction(function () use ($upserts, $counts): void {
            foreach (array_chunk($upserts, 500) as $chunk) {
                PopularDestination::query()->upsert($chunk, ['origin_geohash', 'place_id'], ['ride_count', 'refreshed_at']);
            }

            $stale = PopularDestination::query()
                ->get(['id', 'origin_geohash', 'place_id'])
                ->reject(fn (PopularDestination $row): bool => isset($counts[$row->origin_geohash.'|'.$row->place_id]))
                ->pluck('id');

            foreach ($stale->chunk(500) as $ids) {
                PopularDestination::query()->whereKey($ids->all())->delete();
            }
        });

        return count($upserts);
    }
}
