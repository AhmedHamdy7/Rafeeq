<?php

namespace Database\Factories;

use App\Domains\SupportChat\Models\SupportCannedReply;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportCannedReply>
 */
class SupportCannedReplyFactory extends Factory
{
    protected $model = SupportCannedReply::class;

    public function definition(): array
    {
        return [
            'title' => 'Greeting',
            'body' => 'أهلًا بيك، معاك فريق دعم يوجو. إزاي نقدر نساعدك؟',
        ];
    }
}
