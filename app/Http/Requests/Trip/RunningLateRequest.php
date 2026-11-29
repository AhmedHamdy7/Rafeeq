<?php

namespace App\Http\Requests\Trip;

use Illuminate\Foundation\Http\FormRequest;

final class RunningLateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'minutes' => ['required', 'integer', 'in:5,10,15'],
        ];
    }
}
