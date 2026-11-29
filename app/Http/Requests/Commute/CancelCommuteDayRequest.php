<?php

namespace App\Http\Requests\Commute;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CancelCommuteDayRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'legs' => [$this->isMethod('GET') ? 'sometimes' : 'required', 'string', Rule::in(['both', 'going', 'return'])],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return list<string>
     */
    public function legs(): array
    {
        $legs = (string) ($this->validated('legs') ?? 'both');

        return $legs === 'both' ? ['going', 'return'] : [$legs];
    }
}
