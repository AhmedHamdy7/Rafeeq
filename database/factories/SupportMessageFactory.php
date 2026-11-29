<?php

namespace Database\Factories;

use App\Domains\SupportChat\Enums\SupportSender;
use App\Domains\SupportChat\Models\SupportConversation;
use App\Domains\SupportChat\Models\SupportMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportMessage>
 */
class SupportMessageFactory extends Factory
{
    protected $model = SupportMessage::class;

    public function definition(): array
    {
        return [
            'conversation_id' => SupportConversation::factory(),
            'sender' => SupportSender::Member,
            'body' => 'My driver did not show up this morning.',
        ];
    }
}
