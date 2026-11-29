<?php

namespace App\Http\Requests\Notification;

use App\Domains\Notification\Support\QuickReplies;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class QuickRepliesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'context' => ['required', 'string', Rule::in(QuickReplies::CONTEXTS)],
            'bookingId' => ['required', 'string', 'max:26'],
        ];
    }
}
