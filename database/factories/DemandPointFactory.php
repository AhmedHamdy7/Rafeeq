<?php

namespace Database\Factories;

use App\Domains\Geo\Models\Place;
use App\Domains\Matching\Models\DemandPoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DemandPoint>
 */
class DemandPointFactory extends Factory
{
    protected $model = DemandPoint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'origin_geohash' => 'stq4s3e',
            'place_id' => fn (): string => (string) Place::factory()->create()->id,
            'lat' => 30.0444,
            'lng' => 31.2357,
            'dest_geohash' => fake()->unique()->lexify('stq??'),
            'dest_lat' => 30.0131,
            'dest_lng' => 31.2089,
            'riders' => 2,
            'refreshed_at' => now(),
        ];
    }
}
