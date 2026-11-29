<?php

namespace App\Http\Resources;

use App\Domains\Rating\Enums\RatingTagValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property RatingTagValue $resource
 */
final class RatingTagOptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->resource->value,
            'label' => $this->resource->label(),
        ];
    }
}
