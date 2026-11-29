<?php

namespace App\Http\Requests\Group;

use App\Domains\Group\Enums\GroupLeaveReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class LeaveGroupRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'lastRideDate' => ['nullable', 'date_format:Y-m-d'],
            'reasonCode' => ['required', 'string', Rule::enum(GroupLeaveReason::class)],
        ];
    }
}
