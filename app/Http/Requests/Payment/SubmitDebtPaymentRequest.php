<?php

namespace App\Http\Requests\Payment;

use App\Domains\Payment\Enums\DebtSide;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SubmitDebtPaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'side' => ['required', Rule::enum(DebtSide::class)],
            'amountPiastres' => ['required', 'integer', 'min:100', 'max:10000000'],
            'paymentMethodId' => ['required', 'string', 'max:40'],
            'reference' => ['nullable', 'string', 'min:4', 'max:64'],
            'receiptImage' => [
                'required', 'file',
                'mimes:jpeg,jpg,png,webp',
                'max:'.config('rafeeq.safety.max_evidence_size_kilobytes'),
            ],
        ];
    }

    public function side(): DebtSide
    {
        return DebtSide::from($this->validated('side'));
    }
}
