<?php

namespace Database\Factories;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\PausedRider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PausedRider>
 */
class PausedRiderFactory extends Factory
{
    protected $model = PausedRider::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $request = SeatRequest::factory()->create();

        return [
            'commute_offer_id' => $request->commute_offer_id,
            'seat_request_id' => $request->id,
            'passenger_user_id' => $request->passenger_user_id,
            'weekdays_mask' => 8,
            'paused_at' => now(),
        ];
    }
}
