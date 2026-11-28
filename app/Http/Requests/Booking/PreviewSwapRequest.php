<?php

namespace App\Http\Requests\Booking;

use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewSwapRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'inSeatRequestId' => ['required', 'string', 'size:26'],
            'outMembershipId' => ['required', 'string', 'size:26'],
            'scope' => ['required', 'string', Rule::enum(SeatOfferScope::class)],
            'weekday' => ['required_if:scope,every_weekday', 'nullable', 'string', Rule::enum(Weekday::class)],
            'date' => ['required_if:scope,one_date', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }
}
