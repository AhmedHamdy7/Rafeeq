<?php

namespace App\Domains\Matching\Actions;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Geo\Models\Area;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Geo\Support\NearPlace;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class BuildDemandTripsAction
{
    public const int CELL = 6;

    public const int BUCKET_MINUTES = 30;

    private const int COARSE_DECIMALS = 2;

    public const int MAX_PICKUPS = 6;

    public function execute(): int
    {
        $demands = CommuteDemand::query()
            ->where('status', CommuteDemandStatus::Active->value)
            ->orderBy('id')
            ->get();

        $going = $demands->filter(fn (CommuteDemand $demand): bool => $demand->direction !== CommuteDirection::Return);
        $returns = $demands->filter(fn (CommuteDemand $demand): bool => $demand->direction === CommuteDirection::Return)->keyBy('id');
        $rows = [];

        foreach ($this->groups($going) as $members) {
            $rows[] = $this->row($members, $returns);
        }

        $now = now();
        $known = DemandTrip::query()->pluck('cluster_key')->all();
        $fresh = array_values(array_diff(array_column($rows, 'cluster_key'), $known));

        DB::transaction(function () use ($rows, $now): void {
            foreach (array_chunk($rows, 200) as $chunk) {
                DemandTrip::query()->upsert(
                    array_map(fn (array $row): array => [...$row, 'pickups' => json_encode($row['pickups']), 'demand_ids' => json_encode($row['demand_ids']), 'way_back_demand_ids' => json_encode($row['way_back_demand_ids']), 'refreshed_at' => $now], $chunk),
                    ['cluster_key'],
                    ['origin_geohash', 'origin_label', 'origin_lat', 'origin_lng', 'dest_label', 'dest_lat', 'dest_lng', 'dest_place_id', 'days_mask', 'arrive_by', 'way_back_leave', 'riders', 'way_back_riders', 'pickups', 'demand_ids', 'way_back_demand_ids', 'refreshed_at'],
                );
            }

            DemandTrip::query()->whereNotIn('cluster_key', array_column($rows, 'cluster_key') ?: [''])->delete();
        });

        $this->tellDriversNearby($fresh);

        return count($rows);
    }

    /**
     * @param  Collection<int, CommuteDemand>  $demands
     * @return list<Collection<int, CommuteDemand>>
     */
    private function groups(Collection $demands): array
    {
        $groups = [];

        foreach ($demands->groupBy(fn (CommuteDemand $demand): string => implode('|', [
            Geohash::encode(new Coordinate((float) $demand->origin_lat, (float) $demand->origin_lng), self::CELL),
            $demand->destination_place_id ?? Geohash::encode(new Coordinate((float) $demand->dest_lat, (float) $demand->dest_lng), self::CELL),
            self::bucket((string) $demand->preferred_arrival_end),
        ])) as $same) {
            $components = [];

            foreach ($same as $demand) {
                $mask = (int) $demand->days_mask;
                $joined = null;

                foreach ($components as $index => $component) {
                    if (($component['mask'] & $mask) !== 0) {
                        $joined = $index;
                        break;
                    }
                }

                if ($joined === null) {
                    $components[] = ['mask' => $mask, 'members' => collect([$demand])];
                } else {
                    $components[$joined]['mask'] |= $mask;
                    $components[$joined]['members']->push($demand);
                }
            }

            foreach ($components as $component) {
                $groups[] = $component['members'];
            }
        }

        return $groups;
    }

    /**
     * @param  Collection<int, CommuteDemand>  $members
     * @param  Collection<string, CommuteDemand>  $returns
     * @return array<string, mixed>
     */
    private function row(Collection $members, Collection $returns): array
    {
        $first = $members->first();
        $origin = self::publicPoint((float) $members->avg('origin_lat'), (float) $members->avg('origin_lng'));
        $destination = self::publicPoint((float) $members->avg('dest_lat'), (float) $members->avg('dest_lng'));
        $cell = Geohash::encode(new Coordinate((float) $first->origin_lat, (float) $first->origin_lng), self::CELL);
        $mask = $members->reduce(fn (int $carry, CommuteDemand $demand): int => $carry | (int) $demand->days_mask, 0);
        $bucket = self::bucket((string) $first->preferred_arrival_end);
        $wayBack = $members->map(fn (CommuteDemand $demand): ?CommuteDemand => $demand->paired_demand_id === null ? null : $returns->get($demand->paired_demand_id))->filter();
        $leave = $wayBack->countBy(fn (CommuteDemand $demand): string => substr((string) $demand->leave_at, 0, 5))->sortDesc()->keys()->first();
        $dest = $first->destination_place_id ?? Geohash::encode(new Coordinate((float) $first->dest_lat, (float) $first->dest_lng), self::CELL);

        return [
            'cluster_key' => substr(hash('sha256', implode('|', [$cell, $dest, $bucket, $mask])), 0, 40),
            'origin_geohash' => $cell,
            'origin_label' => Area::nameOf($first->origin_area_id),
            'origin_lat' => $origin['lat'],
            'origin_lng' => $origin['lng'],
            'dest_label' => $first->destination_place_id !== null
                ? Place::query()->find($first->destination_place_id)?->localName()
                : Area::nameOf($first->destination_area_id),
            'dest_lat' => $destination['lat'],
            'dest_lng' => $destination['lng'],
            'dest_place_id' => $first->destination_place_id,
            'days_mask' => $mask,
            'arrive_by' => $bucket.':00',
            'way_back_leave' => $leave === null ? null : $leave.':00',
            'riders' => $members->count(),
            'way_back_riders' => $wayBack->count(),
            'pickups' => $this->pickups($members),
            'demand_ids' => $members->pluck('id')->map(fn ($id): string => (string) $id)->values()->all(),
            'way_back_demand_ids' => $wayBack->pluck('id')->map(fn ($id): string => (string) $id)->values()->all(),
        ];
    }

    /**
     * @return array{lat: float, lng: float, label: string|null}
     */
    private static function publicPoint(float $lat, float $lng): array
    {
        $near = NearPlace::closest(new Coordinate($lat, $lng), (int) config('rafeeq.geo.near_label_metres'));

        if ($near !== null) {
            return [
                'lat' => (float) $near['place']['lat'],
                'lng' => (float) $near['place']['lng'],
                'label' => app()->getLocale() === 'en' ? $near['place']['name'] : $near['place']['nameAr'],
            ];
        }

        return ['lat' => round($lat, self::COARSE_DECIMALS), 'lng' => round($lng, self::COARSE_DECIMALS), 'label' => null];
    }

    /**
     * @param  Collection<int, CommuteDemand>  $members
     * @return list<array{label: string|null, lat: float, lng: float, riders: int}>
     */
    private function pickups(Collection $members): array
    {
        $pickups = [];

        foreach ($members as $demand) {
            $point = self::publicPoint((float) $demand->origin_lat, (float) $demand->origin_lng);
            $key = $point['lat'].','.$point['lng'];

            $pickups[$key] ??= [
                'label' => $point['label'] ?? Area::nameOf($demand->origin_area_id),
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'riders' => 0,
            ];
            $pickups[$key]['riders']++;
        }

        $pickups = array_values($pickups);

        usort($pickups, fn (array $a, array $b): int => $b['riders'] <=> $a['riders']);

        return array_slice($pickups, 0, self::MAX_PICKUPS);
    }

    /**
     * @param  list<string>  $fresh
     */
    private function tellDriversNearby(array $fresh): void
    {
        if ($fresh === []) {
            return;
        }

        $trips = DemandTrip::query()->whereKey($fresh)->get();
        $cells = $trips->pluck('origin_geohash')->unique()->values()->all();

        $homes = UserPlace::query()
            ->where('kind', UserPlaceKind::Home->value)
            ->whereIn('user_id', fn ($query) => $query->select('user_id')->from('driver_profiles'))
            ->get(['user_id', 'lat', 'lng']);

        foreach ($homes as $home) {
            $cell = Geohash::encode($home->coordinate(), self::CELL);

            if (! in_array($cell, $cells, true)) {
                continue;
            }

            $driver = User::query()->find($home->user_id);

            foreach ($trips->where('origin_geohash', $cell) as $trip) {
                if ($driver !== null) {
                    Notifier::send($driver, NotificationType::TripRidersNeedNearYou, ['count' => $trip->riders], ['clusterKey' => (string) $trip->cluster_key], dedupeKey: "trip_riders_need_near_you:{$driver->id}:{$trip->cluster_key}");
                }
            }
        }
    }

    public static function bucket(string $time): string
    {
        $minutes = ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
        $start = intdiv($minutes, self::BUCKET_MINUTES) * self::BUCKET_MINUTES;

        return sprintf('%02d:%02d', intdiv($start, 60), $start % 60);
    }
}
