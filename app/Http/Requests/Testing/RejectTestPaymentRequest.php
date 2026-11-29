<?php

namespace App\Http\Requests\Testing;

use App\Domains\Payment\Enums\DebtPaymentRejectReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RejectTestPaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:255'],
            'reasonCode' => ['nullable', Rule::enum(DebtPaymentRejectReason::class)],
            'receivedPiastres' => ['nullable', 'integer', 'min:1', 'max:10000000'],
        ];
    }
}
