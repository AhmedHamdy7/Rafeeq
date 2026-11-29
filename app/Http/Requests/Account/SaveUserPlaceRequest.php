<?php

namespace App\Http\Requests\Account;

use App\Domains\Identity\Enums\UserPlaceKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveUserPlaceRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'kind' => [$required, Rule::enum(UserPlaceKind::class)],
            'name' => ['sometimes', 'string', 'min:1', 'max:60'],
            'label' => ['sometimes', 'nullable', 'string', 'max:150'],
            'areaLabel' => ['sometimes', 'nullable', 'string', 'max:120'],
            'lat' => [$required, 'numeric', 'between:-90,90'],
            'lng' => [$required, 'numeric', 'between:-180,180'],
            'placeId' => ['sometimes', 'nullable', 'string', 'exists:places,id'],
        ];
    }

    /**
     * @return array{kind?: string, name?: string, label?: string|null, areaLabel?: string|null, lat?: float, lng?: float, placeId?: string|null}
     */
    public function place(): array
    {
        $data = $this->validated();

        foreach (['lat', 'lng'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (float) $data[$key];
            }
        }

        return $data;
    }
}
