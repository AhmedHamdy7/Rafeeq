<?php

namespace App\Domains\Matching\Support;

use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\SearchHistory;
use App\Http\Resources\RecentSearchResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\MissingValue;
use Illuminate\Support\Collection;

final class RecentSearches
{
    public const int MAX_ROWS = 10;

    private const int SCAN = 50;

    /**
     * @param  Collection<int, CommuteDemand>  $demands
     * @return list<array<string, mixed>>
     */
    public static function rows(Request $request, User $user, int $limit, Collection $demands): array
    {
        $history = SearchHistory::query()
            ->forUser((string) $user->id)
            ->limit(self::SCAN)
            ->get();

        $rows = [];
        $seen = [];

        foreach ($history as $search) {
            $criteria = (array) $search->criteria;
            $route = self::routeKey($criteria);

            if ($route === null || isset($seen[$route])) {
                continue;
            }

            $seen[$route] = true;
            $demand = $demands->first(fn (CommuteDemand $demand): bool => self::demandRouteKey($demand) === $route);

            $rows[] = [
                ...(new RecentSearchResource($search))->toArray($request),
                ...SearchCounts::for($user, $criteria),
                'demandId' => $demand?->id,
                'daysMask' => (int) ($criteria['daysMask'] ?? 0),
                'arriveByLocal' => self::time($criteria['arriveBy'] ?? $criteria['arrivalWindowEnd'] ?? null, isset($criteria['leaveAt'])),
                'leaveAtLocal' => self::time($criteria['leaveAt'] ?? null, false),
                'direction' => (string) ($criteria['direction'] ?? 'going'),
            ];

            if (count($rows) >= $limit) {
                break;
            }
        }

        return self::withoutAbsentFields($rows);
    }

    /**
     * @template TRows of array
     *
     * @param  TRows  $rows
     * @return TRows
     */
    private static function withoutAbsentFields(array $rows): array
    {
        foreach ($rows as $index => $row) {
            $rows[$index]['criteria'] = array_filter($row['criteria'], fn (mixed $value): bool => ! $value instanceof MissingValue);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    public static function routeKey(array $criteria): ?string
    {
        if (! isset($criteria['origin']['lat'], $criteria['origin']['lng'], $criteria['destination']['lat'], $criteria['destination']['lng'])) {
            return null;
        }

        return implode('|', [
            round((float) $criteria['origin']['lat'], 3),
            round((float) $criteria['origin']['lng'], 3),
            round((float) $criteria['destination']['lat'], 3),
            round((float) $criteria['destination']['lng'], 3),
        ]);
    }

    public static function demandRouteKey(CommuteDemand $demand): string
    {
        return implode('|', [
            round((float) $demand->origin_lat, 3),
            round((float) $demand->origin_lng, 3),
            round((float) $demand->dest_lat, 3),
            round((float) $demand->dest_lng, 3),
        ]);
    }

    private static function time(mixed $value, bool $skip): ?string
    {
        return $skip || ! is_string($value) || $value === '' ? null : substr($value, 0, 5);
    }
}
