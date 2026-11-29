<?php

namespace App\Http\Requests\Geo;

use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Foundation\Http\FormRequest;

final class PopularPlacesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    public function point(): Coordinate
    {
        return new Coordinate((float) $this->validated('lat'), (float) $this->validated('lng'));
    }
}
