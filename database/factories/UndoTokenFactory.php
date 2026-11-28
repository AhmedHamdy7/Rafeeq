<?php

namespace Database\Factories;

use App\Domains\Identity\Models\User;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class UndoTokenFactory extends Factory
{
    protected $model = UndoToken::class;

    public function definition(): array
    {
        return [
            'token' => Str::random(48),
            'user_id' => User::factory(),
            'action' => UndoableAction::SeatRequestReject,
            'payload_json' => ['seatRequestId' => (string) Str::ulid(), 'outboxEventIds' => []],
            'until' => now()->addSeconds(10),
            'created_at' => now(),
        ];
    }
}
