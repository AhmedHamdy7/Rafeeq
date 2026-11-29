<?php

namespace Database\Factories;

use App\Domains\Identity\Models\OtpChallenge;
use App\Domains\Identity\Models\PhoneChange;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhoneChange>
 */
class PhoneChangeFactory extends Factory
{
    protected $model = PhoneChange::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'phone_e164' => '+2011'.fake()->unique()->numerify('########'),
            'otp_challenge_id' => OtpChallenge::factory(),
            'expires_at' => now()->addMinutes(5),
        ];
    }
}
