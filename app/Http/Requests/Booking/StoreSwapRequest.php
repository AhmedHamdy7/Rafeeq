<?php

namespace App\Http\Requests\Booking;

final class StoreSwapRequest extends PreviewSwapRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
