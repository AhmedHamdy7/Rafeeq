<?php

namespace Database\Factories;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Models\IdempotencyKey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class IdempotencyKeyFactory extends Factory
{
    protected $model = IdempotencyKey::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'key' => (string) Str::uuid(),
            'request_hash' => hash('sha256', Str::random()),
            'response_status' => 200,
            'response_json' => '{"success":true,"data":null,"meta":null}',
            'created_at' => now(),
        ];
    }
}
