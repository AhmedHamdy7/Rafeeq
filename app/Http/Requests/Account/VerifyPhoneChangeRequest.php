<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;

final class VerifyPhoneChangeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[0-9]{4,8}$/'],
        ];
    }
}
