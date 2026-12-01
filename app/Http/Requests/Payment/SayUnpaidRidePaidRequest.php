<?php

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

final class SayUnpaidRidePaidRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
