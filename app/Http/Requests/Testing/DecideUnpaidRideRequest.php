<?php

namespace App\Http\Requests\Testing;

use Illuminate\Foundation\Http\FormRequest;

final class DecideUnpaidRideRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:upheld,overturned'],
        ];
    }
}
