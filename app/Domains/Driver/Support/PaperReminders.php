<?php

namespace App\Domains\Driver\Support;

use App\Domains\Admin\Models\PlatformSetting;
use Carbon\CarbonInterface;

final class PaperReminders
{
    public static function firstDays(): int
    {
        return max(1, (int) PlatformSetting::value('driver.paper_reminder_first_days', config('rafeeq.driver.paper_reminder_first_days')));
    }

    public static function secondDays(): int
    {
        return max(1, (int) PlatformSetting::value('driver.paper_reminder_second_days', config('rafeeq.driver.paper_reminder_second_days')));
    }

    public static function warningDays(): int
    {
        return max(1, (int) PlatformSetting::value('driver.paper_warning_days', config('rafeeq.driver.paper_warning_days')));
    }

    public static function daysLeft(CarbonInterface $endsAt): int
    {
        return (int) max(0, ceil(now()->diffInHours($endsAt, false) / 24));
    }

    public static function stageFor(CarbonInterface $endsAt): ?int
    {
        $left = self::daysLeft($endsAt);

        return match (true) {
            $left <= self::secondDays() => self::secondDays(),
            $left <= self::firstDays() => self::firstDays(),
            default => null,
        };
    }

    public static function due(?CarbonInterface $warnedFor, ?int $warnedDays, CarbonInterface $endsAt): ?int
    {
        $stage = self::stageFor($endsAt);

        if ($stage === null) {
            return null;
        }

        $sameExpiry = $warnedFor !== null && $warnedFor->equalTo($endsAt);

        return ! $sameExpiry || $warnedDays === null || $warnedDays > $stage ? $stage : null;
    }
}
