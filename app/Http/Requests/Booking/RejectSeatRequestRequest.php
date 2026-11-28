<?php

namespace App\Http\Requests\Booking;

use App\Domains\Booking\Enums\DeclineReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RejectSeatRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reasonCode' => ['required', 'string', Rule::enum(DeclineReason::class)],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    public function reason(): DeclineReason
    {
        return DeclineReason::from((string) $this->validated('reasonCode'));
    }
}
