<?php

namespace App\Http\Requests\Notification;

use App\Domains\Notification\Enums\NotificationGroup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateNotificationPreferencesRequest extends FormRequest
{
    public function rules(): array
    {
        $shown = array_map(fn (NotificationGroup $group): string => $group->value, array_unique([...NotificationGroup::PASSENGER, ...NotificationGroup::DRIVER], SORT_REGULAR));

        return [
            'groups' => ['required', 'array', 'min:1', 'max:20'],
            'groups.*.key' => ['required', 'string', Rule::in($shown)],
            'groups.*.enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * @return list<array{key: string, enabled: bool}>
     */
    public function groups(): array
    {
        $groups = [];

        foreach ((array) $this->validated('groups') as $group) {
            $groups[] = ['key' => (string) $group['key'], 'enabled' => (bool) $group['enabled']];
        }

        return $groups;
    }
}
