<?php

namespace App\Http\Resources;

use App\Domains\Booking\Models\CommuteSwap;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CommuteSwap
 */
final class CommuteSwapResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'scope' => $this->resource->scope->value,
            'weekday' => $this->resource->weekday->value,
            'startsDate' => $this->resource->date->toDateString(),
            'status' => strtoupper($this->resource->status->value),
            'appliesAt' => $this->resource->applies_at->toIso8601String(),
            'appliedAt' => $this->resource->applied_at?->toIso8601String(),
            'in' => [
                'seatRequestId' => (string) $this->in_seat_request_id,
                'firstName' => $this->resource->inSeatRequest?->passenger?->public_first_name,
            ],
            'out' => [
                'membershipId' => (string) $this->out_membership_id,
                'firstName' => $this->resource->outMembership?->user?->public_first_name,
            ],
        ];
    }
}
