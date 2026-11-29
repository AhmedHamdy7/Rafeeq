<?php

namespace Database\Factories;

use App\Domains\Identity\Models\User;
use App\Domains\SupportChat\Enums\SupportConversationStatus;
use App\Domains\SupportChat\Models\SupportConversation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportConversation>
 */
class SupportConversationFactory extends Factory
{
    protected $model = SupportConversation::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => SupportConversationStatus::Open,
            'last_message_at' => now(),
        ];
    }
}
