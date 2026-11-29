<?php

namespace App\Http\Requests\Testing;

use Illuminate\Foundation\Http\FormRequest;

final class PlateDayRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'bookingId' => ['required', 'string', 'max:26'],
        ];
    }
}
