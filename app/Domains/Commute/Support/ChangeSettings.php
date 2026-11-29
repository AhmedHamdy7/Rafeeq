<?php

namespace App\Domains\Commute\Support;

use App\Domains\Admin\Models\PlatformSetting;

final class ChangeSettings
{
    public static function noticeDays(): int
    {
        return max(1, (int) PlatformSetting::value('commute.change_notice_days', config('rafeeq.commute.change_notice_days')));
    }

    public static function reminderHours(): int
    {
        return max(1, (int) PlatformSetting::value('commute.change_reminder_hours', config('rafeeq.commute.change_reminder_hours')));
    }
}
