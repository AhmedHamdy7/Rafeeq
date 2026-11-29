<?php

namespace App\Http\Requests\Trip;

use Illuminate\Foundation\Http\FormRequest;

final class TickCashRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'bookingId' => ['required', 'string', 'max:26'],
            'paid' => ['required', 'boolean'],
        ];
    }
}
