<?php

namespace App\Domains\Notification\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationGroup;
use App\Domains\Notification\Models\NotificationPreference;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

final readonly class UpdateNotificationPreferencesAction
{
    /**
     * @param  list<array{key: string, enabled: bool}>  $groups
     */
    public function execute(User $user, array $groups): void
    {
        foreach ($groups as $group) {
            if (NotificationGroup::from($group['key'])->isLocked() && ! $group['enabled']) {
                throw DomainException::of(ErrorCode::NotificationGroupLocked, fields: ['key' => [$group['key']]]);
            }
        }

        DB::transaction(function () use ($user, $groups): void {
            foreach ($groups as $group) {
                NotificationPreference::query()->updateOrCreate(
                    ['user_id' => $user->id, 'group_key' => NotificationGroup::from($group['key'])->value],
                    ['enabled' => (bool) $group['enabled']],
                );
            }
        });
    }
}
