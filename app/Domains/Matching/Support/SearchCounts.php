<?php

namespace App\Domains\Matching\Support;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Actions\SearchCommutesAction;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class SearchCounts
{
    /**
     * @param  array<string, mixed>  $criteria
     * @return array{matchCount: int, routeMatchCount: int}
     */
    public static function for(User $passenger, array $criteria): array
    {
        return [
            'matchCount' => self::count($passenger, $criteria),
            'routeMatchCount' => self::count($passenger, self::anyTime($criteria)),
        ];
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    public static function count(User $passenger, array $criteria): int
    {
        try {
            $parsed = SearchCriteria::fromArray($criteria);
        } catch (Throwable) {
            return 0;
        }

        $key = 'search-count:'.$parsed->signature((string) $passenger->id).':'.SupplyVersion::of($parsed->origin);
        $ttl = max(1, (int) PlatformSetting::value('search.count_cache_seconds', config('rafeeq.search.count_cache_seconds')));

        return (int) Cache::remember($key, $ttl, fn (): int => count(array_filter(
            app(SearchCommutesAction::class)->execute($passenger, $parsed),
            fn ($result): bool => $result->offer->driver_profile_id !== $passenger->id,
        )));
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>
     */
    public static function anyTime(array $criteria): array
    {
        unset($criteria['arriveBy'], $criteria['leaveAt'], $criteria['dateFrom'], $criteria['dateTo'], $criteria['dates']);

        return [
            ...$criteria,
            'daysMask' => 127,
            'arrivalWindowStart' => '00:00',
            'arrivalWindowEnd' => '23:59',
            'flexibilityMinutes' => 0,
        ];
    }
}
