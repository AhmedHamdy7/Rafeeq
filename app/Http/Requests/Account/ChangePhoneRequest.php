<?php

namespace App\Http\Requests\Account;

use App\Domains\Shared\ValueObjects\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

final class ChangePhoneRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:20'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('phone')) {
                    return;
                }

                try {
                    PhoneNumber::fromRaw((string) $this->input('phone'));
                } catch (InvalidArgumentException) {
                    $validator->errors()->add('phone', __('errors.AUTH_PHONE_INVALID'));
                }
            },
        ];
    }

    public function phone(): PhoneNumber
    {
        return PhoneNumber::fromRaw((string) $this->input('phone'));
    }
}
