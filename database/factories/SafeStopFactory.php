<?php

namespace Database\Factories;

use App\Domains\Geo\Models\SafeStop;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SafeStop>
 */
class SafeStopFactory extends Factory
{
    protected $model = SafeStop::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'label' => 'Ring Road · Exit 12',
            'label_ar' => 'الدائري · مخرج ١٢',
            'lat' => 30.0624,
            'lng' => 31.3614,
            'point' => new Coordinate(30.0624, 31.3614),
            'active' => true,
        ];
    }
}
