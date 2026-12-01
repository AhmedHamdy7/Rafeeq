<?php

namespace App\Http\Requests\Trip;

use Illuminate\Foundation\Http\FormRequest;

final class RegisterLiveActivityRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'pushToken' => ['required', 'string', 'max:512'],
            'platform' => ['required', 'string', 'in:ios,android'],
            'fcmToken' => ['required_if:platform,ios', 'nullable', 'string', 'max:512'],
        ];
    }
}
