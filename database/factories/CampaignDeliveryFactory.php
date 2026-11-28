<?php

namespace Database\Factories;

use App\Domains\Campaign\Models\Campaign;
use App\Domains\Campaign\Models\CampaignDelivery;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CampaignDelivery>
 */
class CampaignDeliveryFactory extends Factory
{
    protected $model = CampaignDelivery::class;

    public function definition(): array
    {
        return [
            'campaign_id' => Campaign::factory(),
            'user_id' => User::factory(),
            'run_key' => 'once',
        ];
    }
}
