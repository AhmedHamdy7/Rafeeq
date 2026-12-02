<?php

namespace Database\Factories;

use App\Domains\Geo\Models\StarterPlace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StarterPlace>
 */
class StarterPlaceFactory extends Factory
{
    protected $model = StarterPlace::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'label' => 'Smart Village',
            'label_ar' => 'القرية الذكية',
            'area_label' => '6th of October',
            'area_label_ar' => '٦ أكتوبر',
            'lat' => 30.0714,
            'lng' => 30.9716,
            'sort_order' => 1,
            'active' => true,
        ];
    }
}
