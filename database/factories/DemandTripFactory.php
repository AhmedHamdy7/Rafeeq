<?php

namespace Database\Factories;

use App\Domains\Matching\Models\DemandTrip;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DemandTrip>
 */
class DemandTripFactory extends Factory
{
    protected $model = DemandTrip::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cluster_key' => substr(hash('sha256', fake()->unique()->uuid()), 0, 40),
            'origin_geohash' => 'stq4s3',
            'origin_label' => null,
            'origin_lat' => 30.0444,
            'origin_lng' => 31.2357,
            'dest_label' => null,
            'dest_lat' => 30.0131,
            'dest_lng' => 31.2089,
            'dest_place_id' => null,
            'days_mask' => 31,
            'arrive_by' => '08:00:00',
            'way_back_leave' => null,
            'riders' => 3,
            'way_back_riders' => 0,
            'pickups' => [],
            'demand_ids' => [],
            'way_back_demand_ids' => [],
            'refreshed_at' => now(),
        ];
    }
}
