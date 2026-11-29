<?php

namespace App\Domains\Trip\Support;

use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Support\FeeSettings;
use Carbon\CarbonImmutable;

final class EveningCheck
{
    public const string TIMEZONE = 'Africa/Cairo';

    public static function freeUntil(ScheduledTrip $trip): ?CarbonImmutable
    {
        return $trip->departure_at === null
            ? null
            : CarbonImmutable::instance($trip->departure_at)->subHours(FeeSettings::lateCancelHours());
    }

    public static function skipIsFree(ScheduledTrip $trip, ?CarbonImmutable $now = null): bool
    {
        $until = self::freeUntil($trip);

        return $until !== null && ($now ?? CarbonImmutable::now())->lessThan($until);
    }

    public static function local(?CarbonImmutable $at): ?CarbonImmutable
    {
        return $at?->setTimezone(self::TIMEZONE);
    }

    public static function dueFor(int $hour, ?CarbonImmutable $now = null): ?string
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone(self::TIMEZONE);

        return $local->hour >= $hour ? $local->addDay()->toDateString() : null;
    }
}
