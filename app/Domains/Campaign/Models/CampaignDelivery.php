<?php

namespace App\Domains\Campaign\Models;

use App\Domains\Identity\Models\User;
use Database\Factories\CampaignDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One member reached by one run of a campaign. Unique per (campaign, member, run). */
#[Fillable(['campaign_id', 'user_id', 'run_key', 'notification_id'])]
class CampaignDelivery extends Model
{
    /** @use HasFactory<CampaignDeliveryFactory> */
    use HasFactory, HasUlids;

    public const ?string UPDATED_AT = null;

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
