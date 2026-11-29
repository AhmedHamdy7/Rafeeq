<?php

namespace App\Domains\Commute\Models;

use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\CommuteDirection;
use Database\Factories\ChangeProposalFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChangeProposal extends Model
{
    /** @use HasFactory<ChangeProposalFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => ChangeProposalStatus::class,
            'changes' => 'array',
            'previous' => 'array',
            'effective_from' => 'date',
            'applied_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function commuteOffer(): BelongsTo
    {
        return $this->belongsTo(CommuteOffer::class);
    }

    public function linkedCommuteOffer(): BelongsTo
    {
        return $this->belongsTo(CommuteOffer::class, 'linked_commute_offer_id');
    }

    public function riders(): HasMany
    {
        return $this->hasMany(ChangeProposalRider::class);
    }

    /**
     * @return array<string, CommuteOffer>
     */
    public function legs(): array
    {
        $this->loadMissing(['commuteOffer', 'linkedCommuteOffer']);

        $legs = [];

        foreach ([$this->commuteOffer, $this->linkedCommuteOffer] as $offer) {
            if ($offer !== null) {
                $legs[$offer->direction->value] = $offer;
            }
        }

        return $legs;
    }

    public function leg(CommuteDirection $direction): ?CommuteOffer
    {
        return $this->legs()[$direction->value] ?? null;
    }

    /**
     * @return list<string>
     */
    public function commuteIds(): array
    {
        return array_values(array_filter([(string) $this->commute_offer_id, (string) $this->linked_commute_offer_id]));
    }
}
