<?php

namespace Database\Factories;

use App\Domains\Driver\Models\DriverEarningsDay;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriverEarningsDay>
 */
class DriverEarningsDayFactory extends Factory
{
    protected $model = DriverEarningsDay::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'driver_id' => User::factory(),
            'date' => now()->toDateString(),
            'kept_piastres' => 6_800,
            'rides' => 1,
        ];
    }
}
