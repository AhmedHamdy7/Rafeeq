<?php

namespace App\Domains\Commute\Models;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use Database\Factories\PausedRiderFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PausedRider extends Model
{
    /** @use HasFactory<PausedRiderFactory> */
    use HasFactory, HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'weekdays_mask' => 'integer',
            'paused_at' => 'datetime',
            'offered_at' => 'datetime',
        ];
    }

    public function commuteOffer(): BelongsTo
    {
        return $this->belongsTo(CommuteOffer::class);
    }

    public function groupMember(): BelongsTo
    {
        return $this->belongsTo(GroupMember::class);
    }

    public function seatRequest(): BelongsTo
    {
        return $this->belongsTo(SeatRequest::class);
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_user_id');
    }
}
