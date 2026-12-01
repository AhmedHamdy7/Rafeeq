<?php

namespace App\Domains\Notification\Enums;

enum NotificationGroup: string
{
    case RideDay = 'ride_day';
    case EveningBefore = 'evening_before';
    case DriverAnswers = 'driver_answers';
    case WatchedRoutes = 'watched_routes';
    case Messages = 'messages';
    case FeesWarnings = 'fees_warnings';
    case Reminders = 'reminders';
    case News = 'news';
    case DriveDay = 'drive_day';
    case NewRequests = 'new_requests';
    case RidersAnswers = 'riders_answers';
    case YugoFee = 'yugo_fee';
    case Papers = 'papers';
    case Safety = 'safety';
    case InboxOnly = 'inbox_only';

    public const array PASSENGER = [
        self::RideDay, self::EveningBefore, self::DriverAnswers, self::WatchedRoutes, self::Messages, self::FeesWarnings, self::Reminders, self::News,
    ];

    public const array DRIVER = [
        self::DriveDay, self::EveningBefore, self::NewRequests, self::RidersAnswers, self::Messages, self::YugoFee, self::Papers, self::Reminders, self::News,
    ];

    /**
     * The heading a group sits under on the notification settings screen, for that role.
     */
    public function section(string $role): string
    {
        return match ($this) {
            self::RideDay, self::EveningBefore => $role === 'driver' ? 'drives' : 'rides',
            self::DriveDay => 'drives',
            self::Reminders => $role === 'driver' ? 'drives' : 'rides',
            self::DriverAnswers, self::WatchedRoutes => 'requests_routes',
            self::NewRequests, self::RidersAnswers => 'riders',
            self::Messages => $role === 'driver' ? 'riders' : 'requests_routes',
            default => 'money_account',
        };
    }

    public function isLocked(): bool
    {
        return in_array($this, [self::RideDay, self::FeesWarnings, self::DriveDay, self::YugoFee, self::Papers, self::Safety], true);
    }

    public function startsOn(): bool
    {
        return $this !== self::News;
    }

    public function pushes(): bool
    {
        return $this !== self::InboxOnly;
    }
}
