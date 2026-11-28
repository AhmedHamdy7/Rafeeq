<?php

namespace App\Domains\Booking\Models;

use App\Domains\Booking\Enums\CommuteSwapStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Shared\Enums\Weekday;
use Database\Factories\CommuteSwapFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommuteSwap extends Model
{
    /** @use HasFactory<CommuteSwapFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'scope' => SeatOfferScope::class,
            'weekday' => Weekday::class,
            'date' => 'date',
            'status' => CommuteSwapStatus::class,
            'applies_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function commuteOffer(): BelongsTo
    {
        return $this->belongsTo(CommuteOffer::class);
    }

    public function inSeatRequest(): BelongsTo
    {
        return $this->belongsTo(SeatRequest::class, 'in_seat_request_id');
    }

    public function outMembership(): BelongsTo
    {
        return $this->belongsTo(GroupMember::class, 'out_membership_id');
    }
}
