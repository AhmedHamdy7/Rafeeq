<?php

namespace Database\Factories;

use App\Domains\Support\Models\SupportConversation;
use App\Domains\Support\Models\SupportMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportMessage>
 */
class SupportMessageFactory extends Factory
{
    protected $model = SupportMessage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'support_conversation_id' => SupportConversation::factory(),
            'author' => SupportMessage::MEMBER,
            'body' => fake()->sentence(),
        ];
    }
}
