<?php

namespace App\Domains\Commute\Models;

use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Enums\Weekday;
use Database\Factories\ChangeProposalRiderFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChangeProposalRider extends Model
{
    /** @use HasFactory<ChangeProposalRiderFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'legs' => 'array',
            'weekdays_mask' => 'integer',
            'last_ride_date' => 'date',
            'answer_by' => 'datetime',
            'response' => ChangeRiderResponse::class,
            'responded_at' => 'datetime',
            'answer_count' => 'integer',
            'reminded_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function changeProposal(): BelongsTo
    {
        return $this->belongsTo(ChangeProposal::class);
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_user_id');
    }

    /**
     * @return list<string>
     */
    public function weekdayCodes(): array
    {
        return array_map(fn (Weekday $day): string => $day->value, Weekday::inMask($this->weekdays_mask));
    }
}
