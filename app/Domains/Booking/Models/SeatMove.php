<?php

namespace App\Domains\Booking\Models;

use App\Domains\Booking\Enums\SeatMoveStatus;
use App\Domains\Shared\Enums\Weekday;
use Database\Factories\SeatMoveFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['seat_request_id', 'commute_offer_id', 'vehicle_id', 'previous_vehicle_id', 'from_weekday', 'to_weekday', 'booking_ids', 'status'])]
class SeatMove extends Model
{
    /** @use HasFactory<SeatMoveFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'from_weekday' => Weekday::class,
            'to_weekday' => Weekday::class,
            'booking_ids' => 'array',
            'status' => SeatMoveStatus::class,
            'declined_at' => 'datetime',
        ];
    }

    public function seatRequest(): BelongsTo
    {
        return $this->belongsTo(SeatRequest::class);
    }
}
