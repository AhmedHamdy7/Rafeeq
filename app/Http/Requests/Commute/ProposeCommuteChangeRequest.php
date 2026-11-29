<?php

namespace App\Http\Requests\Commute;

use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Geo\Support\PointArea;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class ProposeCommuteChangeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'effectiveFrom' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'daysMask' => ['nullable', 'integer', 'between:1,127'],
            'arriveByLocal' => ['nullable', 'date_format:H:i,H:i:s'],
            'leaveAtLocal' => ['nullable', 'date_format:H:i,H:i:s'],
            'pickupPoints' => ['sometimes', 'array', 'max:'.RouteSettings::maxPickupStops()],
            'pickupPoints.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'pickupPoints.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'pickupPoints.*.address' => ['nullable', 'string', 'max:255'],
            'pickupPoints.*.label' => ['nullable', 'string', 'max:255'],
            ...PointArea::rules('pickupPoints.*'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $proposesSomething = $this->filled('daysMask')
                || $this->filled('arriveByLocal')
                || $this->filled('leaveAtLocal')
                || is_array($this->input('pickupPoints'));

            if (! $proposesSomething) {
                $validator->errors()->add('changes', __('validation.custom.change_proposal.required'));
            }
        });
    }
}
