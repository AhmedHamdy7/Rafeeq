<?php

namespace Database\Factories;

use App\Domains\Identity\Models\AccountRideRules;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AccountRideRulesFactory extends Factory
{
    protected $model = AccountRideRules::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'women_only' => false,
            'no_smoking' => true,
            'ac_on' => true,
            'quiet' => false,
            'small_bags' => false,
        ];
    }
}
