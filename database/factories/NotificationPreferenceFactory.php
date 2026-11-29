<?php

namespace Database\Factories;

use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationGroup;
use App\Domains\Notification\Models\NotificationPreference;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationPreference>
 */
class NotificationPreferenceFactory extends Factory
{
    protected $model = NotificationPreference::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'group_key' => NotificationGroup::News,
            'enabled' => true,
        ];
    }
}
