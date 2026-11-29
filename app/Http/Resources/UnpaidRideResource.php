<?php

namespace App\Http\Resources;

use App\Domains\Payment\Models\UnpaidRide;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UnpaidRide
 */
final class UnpaidRideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'type' => 'unpaid_ride',
            'bookingId' => (string) $this->booking_id,
            'settleBookingId' => $this->settle_booking_id === null ? null : (string) $this->settle_booking_id,
            'amountPiastres' => (int) $this->amount_piastres,
            'status' => strtoupper($this->status->value),
            'settleBy' => $this->settle_by?->toIso8601String(),
            'disputedAt' => $this->disputed_at?->toIso8601String(),
            'answerBy' => $this->answer_by?->toIso8601String(),
            'decision' => $this->decision,
            'decidedAt' => $this->decided_at?->toIso8601String(),
        ];
    }
}
