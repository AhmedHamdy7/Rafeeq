<?php

namespace Database\Factories;

use App\Domains\Booking\Models\Booking;
use App\Domains\Trip\Models\LiveActivity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LiveActivity>
 */
class LiveActivityFactory extends Factory
{
    protected $model = LiveActivity::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'user_id' => fn (array $row): string => (string) Booking::query()->findOrFail($row['booking_id'])->passenger_user_id,
            'platform' => 'ios',
            'push_token' => 'live-activity-token',
        ];
    }
}
