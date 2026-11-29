<?php

namespace Database\Factories;

use App\Domains\Identity\Models\User;
use App\Domains\Support\Models\SupportConversation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportConversation>
 */
class SupportConversationFactory extends Factory
{
    protected $model = SupportConversation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'last_message_at' => now(),
        ];
    }
}
