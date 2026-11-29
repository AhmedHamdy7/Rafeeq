<?php

namespace App\Http\Requests\Commute;

use App\Domains\Commute\Enums\ChangeRiderResponse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RespondToChangeProposalRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'response' => ['required', 'string', Rule::in([ChangeRiderResponse::Keep->value, ChangeRiderResponse::Leave->value])],
        ];
    }
}
