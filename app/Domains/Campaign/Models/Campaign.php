<?php

namespace App\Domains\Campaign\Models;

use App\Domains\Admin\Enums\AnnouncementAudience;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Campaign\Enums\CampaignKind;
use App\Domains\Campaign\Enums\CampaignPurpose;
use App\Domains\Campaign\Enums\CampaignTrigger;
use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A notification campaign: what to say, to whom, and when. See the migration for the fields. */
#[Fillable([
    'name', 'kind', 'purpose', 'audience', 'trigger', 'trigger_days', 'scheduled_for', 'days_mask',
    'send_time', 'title_ar', 'title_en', 'body_ar', 'body_en', 'link', 'push', 'active', 'created_by',
])]
class Campaign extends Model
{
    /** @use HasFactory<CampaignFactory> */
    use HasFactory, HasUlids;

    /** Sunday first, as `days_mask` bit 0 — the same order as the app's commute days. */
    public const array WEEKDAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    protected function casts(): array
    {
        return [
            'kind' => CampaignKind::class,
            'purpose' => CampaignPurpose::class,
            'audience' => AnnouncementAudience::class,
            'trigger' => CampaignTrigger::class,
            'trigger_days' => 'integer',
            'scheduled_for' => 'datetime',
            'days_mask' => 'integer',
            'push' => 'boolean',
            'active' => 'boolean',
            'last_run_at' => 'datetime',
            'finished_at' => 'datetime',
            'sent_count' => 'integer',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(CampaignDelivery::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'created_by');
    }

    /** Whether weekday `$dayOfWeek` (0 = Sunday) is one of the recurring days. */
    public function runsOn(int $dayOfWeek): bool
    {
        return ((int) $this->days_mask & (1 << $dayOfWeek)) !== 0;
    }
}
