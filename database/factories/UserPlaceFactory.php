<?php

namespace Database\Factories;

use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserPlace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserPlace>
 */
class UserPlaceFactory extends Factory
{
    protected $model = UserPlace::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => UserPlaceKind::Home,
            'name' => 'Home',
            'label' => 'Rehab Gate 2',
            'area_label' => 'Rehab City',
            'lat' => fake()->latitude(29.8, 30.2),
            'lng' => fake()->longitude(31.0, 31.6),
        ];
    }

    public function work(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => UserPlaceKind::Work,
            'name' => 'Work',
            'label' => 'Smart Village B6',
            'area_label' => 'Smart Village',
        ]);
    }
}
