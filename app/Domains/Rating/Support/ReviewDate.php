<?php

namespace App\Domains\Rating\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class ReviewDate
{
    public const string TIMEZONE = 'Africa/Cairo';

    public const string THIS_WEEK = 'this_week';

    public const string LAST_WEEK = 'last_week';

    public static function relative(CarbonInterface $at, ?CarbonInterface $now = null): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone(self::TIMEZONE);
        $thisWeek = CarbonImmutable::instance($now ?? CarbonImmutable::now())
            ->setTimezone(self::TIMEZONE)
            ->startOfWeek(CarbonImmutable::SATURDAY);

        if ($local->gte($thisWeek)) {
            return self::THIS_WEEK;
        }

        if ($local->gte($thisWeek->subWeek())) {
            return self::LAST_WEEK;
        }

        return $local->format('Y-m');
    }
}
