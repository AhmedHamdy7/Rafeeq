<?php

namespace App\Http\Requests\Support;

use Illuminate\Foundation\Http\FormRequest;

final class SendSupportMessageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'body' => ['required_without:image', 'nullable', 'string', 'max:2000'],
            'image' => ['sometimes', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:8192'],
            'context' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }
}
