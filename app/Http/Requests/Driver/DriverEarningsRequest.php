<?php

namespace App\Http\Requests\Driver;

use App\Domains\Driver\Support\DriverEarnings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class DriverEarningsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'month' => ['sometimes', 'date_format:Y-m'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:512'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function month(): CarbonImmutable
    {
        $month = $this->validated('month');

        return is_string($month)
            ? CarbonImmutable::createFromFormat('!Y-m', $month, DriverEarnings::TIMEZONE)->startOfMonth()
            : CarbonImmutable::now(DriverEarnings::TIMEZONE)->startOfMonth();
    }
}
