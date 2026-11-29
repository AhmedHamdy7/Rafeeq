<?php

namespace App\Http\Requests\Group;

use Illuminate\Foundation\Http\FormRequest;

final class LeaveGroupPreviewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'lastRideDate' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
