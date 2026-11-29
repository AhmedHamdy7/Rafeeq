<?php

namespace App\Domains\Notification\Support;

use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationGroup;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\NotificationPreference;

final class NotificationPreferences
{
    public static function pushAllowed(User $user, NotificationType $type): bool
    {
        $group = $type->group();

        if (! $group->pushes()) {
            return false;
        }

        return $group->isLocked() || self::enabled($user, $group);
    }

    public static function enabled(User $user, NotificationGroup $group): bool
    {
        if ($group->isLocked()) {
            return true;
        }

        $stored = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->where('group_key', $group->value)
            ->value('enabled');

        return $stored === null ? $group->startsOn() : (bool) $stored;
    }

    /**
     * @return array<string, bool>
     */
    public static function all(User $user): array
    {
        $stored = NotificationPreference::query()->where('user_id', $user->id)->pluck('enabled', 'group_key');
        $all = [];

        foreach (NotificationGroup::cases() as $group) {
            $all[$group->value] = $group->isLocked() || (bool) ($stored[$group->value] ?? $group->startsOn());
        }

        return $all;
    }
}
