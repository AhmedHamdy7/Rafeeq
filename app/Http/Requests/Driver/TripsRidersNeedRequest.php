<?php

namespace App\Http\Requests\Driver;

use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Foundation\Http\FormRequest;

final class TripsRidersNeedRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'near' => ['sometimes', 'nullable', 'string', 'regex:/^(anywhere|-?\d+(\.\d+)?,-?\d+(\.\d+)?)$/'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:80'],
        ];
    }

    public function near(): ?Coordinate
    {
        $near = (string) ($this->validated('near') ?? 'anywhere');

        if ($near === 'anywhere') {
            return null;
        }

        [$lat, $lng] = array_map('floatval', explode(',', $near));

        return new Coordinate($lat, $lng);
    }
}
