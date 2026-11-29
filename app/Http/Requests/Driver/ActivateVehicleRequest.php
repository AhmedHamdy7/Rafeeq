<?php

namespace App\Http\Requests\Driver;

use App\Domains\Shared\Enums\Weekday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ActivateVehicleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'moves' => ['sometimes', 'array', 'max:50'],
            'moves.*.membershipId' => ['required', 'string', 'size:26'],
            'moves.*.toWeekday' => ['required', Rule::enum(Weekday::class)],
            'keepOldCar' => ['sometimes', 'array', 'max:14'],
            'keepOldCar.*.commuteId' => ['required', 'string', 'size:26'],
            'keepOldCar.*.weekday' => ['required', Rule::enum(Weekday::class)],
            'keepOldCar.*.untilDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    /**
     * @return list<array{membershipId: string, toWeekday: string}>
     */
    public function moves(): array
    {
        $moves = [];

        foreach ((array) $this->validated('moves', []) as $move) {
            $moves[] = ['membershipId' => (string) $move['membershipId'], 'toWeekday' => (string) $move['toWeekday']];
        }

        return $moves;
    }

    /**
     * @return list<array{commuteId: string, weekday: string, untilDate: string}>
     */
    public function keepOldCar(): array
    {
        $keep = [];

        foreach ((array) $this->validated('keepOldCar', []) as $row) {
            $keep[] = ['commuteId' => (string) $row['commuteId'], 'weekday' => (string) $row['weekday'], 'untilDate' => (string) $row['untilDate']];
        }

        return $keep;
    }
}
