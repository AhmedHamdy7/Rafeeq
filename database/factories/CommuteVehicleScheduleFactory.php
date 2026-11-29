<?php

namespace Database\Factories;

use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommuteVehicleSchedule>
 */
class CommuteVehicleScheduleFactory extends Factory
{
    protected $model = CommuteVehicleSchedule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'commute_offer_id' => CommuteOffer::factory(),
            'weekday' => Weekday::Sun,
            'vehicle_id' => Vehicle::factory(),
            'from_date' => now()->toDateString(),
        ];
    }
}
