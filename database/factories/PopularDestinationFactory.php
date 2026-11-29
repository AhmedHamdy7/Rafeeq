<?php

namespace Database\Factories;

use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Models\PopularDestination;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PopularDestination>
 */
class PopularDestinationFactory extends Factory
{
    protected $model = PopularDestination::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'origin_geohash' => 'stq4s8',
            'place_id' => Place::factory(),
            'ride_count' => fake()->numberBetween(1, 30),
            'refreshed_at' => now(),
        ];
    }
}
