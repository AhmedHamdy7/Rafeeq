<?php

namespace App\Http\Requests\Driver;

use Illuminate\Foundation\Http\FormRequest;

final class DriverDrivesWeekRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }
}
