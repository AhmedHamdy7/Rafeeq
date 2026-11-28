<?php

namespace App\Domains\Geo\Support;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\WalkTime;

final class WalkEstimate
{
    public static function between(Coordinate $from, Coordinate $to): WalkTime
    {
        return self::forStraightMetres(Haversine::between($from, $to)->metres);
    }

    public static function forStraightMetres(int $metres): WalkTime
    {
        $factor = max(100, (int) PlatformSetting::value('geo.walk_detour_factor_percent', config('rafeeq.geo.walk_detour_factor_percent')));
        $perMinute = max(1, (int) PlatformSetting::value('geo.walk_meters_per_minute', config('rafeeq.geo.walk_meters_per_minute')));

        return WalkTime::fromMinutes((int) ceil(max(0, $metres) * $factor / 100 / $perMinute));
    }

    public static function forWalkingMetres(int $metres): WalkTime
    {
        $perMinute = max(1, (int) PlatformSetting::value('geo.walk_meters_per_minute', config('rafeeq.geo.walk_meters_per_minute')));

        return WalkTime::fromMinutes((int) ceil(max(0, $metres) / $perMinute));
    }

    public static function cacheDays(): int
    {
        return max(1, (int) PlatformSetting::value('geo.walk_cache_days', config('rafeeq.geo.walk_cache_days')));
    }
}
