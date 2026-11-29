<?php

namespace App\Http\Resources;

use App\Domains\Identity\Models\UserPlace;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserPlace
 */
final class UserPlaceResource extends JsonResource
{
    /**
     * @return array{id: string, kind: string, name: string, label: string|null, areaLabel: string|null, lat: float, lng: float, placeId: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'kind' => $this->kind->value,
            'name' => (string) $this->name,
            'label' => $this->label,
            'areaLabel' => $this->area_label,
            'lat' => (float) $this->lat,
            'lng' => (float) $this->lng,
            'placeId' => $this->place_id,
        ];
    }
}
