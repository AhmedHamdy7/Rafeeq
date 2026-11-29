<?php

namespace App\Domains\Driver\Support;

use App\Domains\Driver\Jobs\RebuildEarningsDay;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final class DriverEarnings
{
    public const string TIMEZONE = 'Africa/Cairo';

    public static function dayOf(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::TIMEZONE)->toDateString();
    }

    public static function queue(?string $driverId, ?DateTimeInterface ...$moments): void
    {
        if ($driverId === null || $driverId === '') {
            return;
        }

        $days = array_unique(array_map(fn (DateTimeInterface $at): string => self::dayOf($at), array_filter($moments)));

        foreach ($days as $day) {
            RebuildEarningsDay::dispatch($driverId, $day)->afterCommit();
        }
    }
}
