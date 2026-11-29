<?php

namespace Database\Factories;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UnpaidRide>
 */
class UnpaidRideFactory extends Factory
{
    protected $model = UnpaidRide::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'passenger_user_id' => fn (array $row): string => (string) Booking::query()->findOrFail($row['booking_id'])->passenger_user_id,
            'driver_user_id' => fn (array $row): string => (string) Booking::query()->findOrFail($row['booking_id'])->driver_profile_id,
            'amount_piastres' => 8500,
            'status' => UnpaidRideStatus::Open,
            'settle_by' => now()->addDays(14),
        ];
    }
}
