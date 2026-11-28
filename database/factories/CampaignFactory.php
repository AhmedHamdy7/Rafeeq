<?php

namespace Database\Factories;

use App\Domains\Admin\Enums\AnnouncementAudience;
use App\Domains\Campaign\Enums\CampaignKind;
use App\Domains\Campaign\Enums\CampaignPurpose;
use App\Domains\Campaign\Models\Campaign;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Campaign>
 */
class CampaignFactory extends Factory
{
    protected $model = Campaign::class;

    public function definition(): array
    {
        return [
            'name' => 'Weekend reminder',
            'kind' => CampaignKind::Once,
            'purpose' => CampaignPurpose::Service,
            'audience' => AnnouncementAudience::Everyone,
            'scheduled_for' => now(),
            'title_ar' => 'احجز رحلات الأسبوع الجاي',
            'title_en' => 'Book next week’s rides',
            'body_ar' => 'المقاعد بتخلص بسرعة، احجز مكانك دلوقتي.',
            'body_en' => 'Seats go fast — book yours now.',
            'push' => true,
            'active' => true,
        ];
    }
}
