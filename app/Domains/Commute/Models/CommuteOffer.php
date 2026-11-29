<?php

namespace App\Domains\Commute\Models;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteAudience;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\CommuteOperationReason;
use App\Domains\Commute\Enums\CommuteRuleKey;
use App\Domains\Commute\Enums\CommuteType;
use App\Domains\Commute\Support\RideRules;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Models\Corridor;
use App\Domains\Geo\Support\DrawableRoad;
use App\Domains\Group\Models\CommuteGroup;
use Database\Factories\CommuteOfferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'driver_profile_id', 'vehicle_id', 'corridor_id', 'commute_type', 'direction',
    'seats_total', 'currency', 'max_detour_minutes',
    'max_walk_minutes', 'form_step', 'audience', 'min_trust_level', 'allows_custom_pickup',
])]
class CommuteOffer extends Model
{
    /** @use HasFactory<CommuteOfferFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'source_demand_ids' => 'array',
            'riders_told_at' => 'datetime',
            'auto_book_enabled' => 'boolean',
            'auto_book_offered_at' => 'datetime',
            'auto_book_answered_at' => 'datetime',
            'commute_type' => CommuteType::class,
            'status' => CommuteOfferStatus::class,
            'direction' => CommuteDirection::class,
            'seats_total' => 'integer',
            /*
             * 🔒 The current automatic price, written only by the server when days are generated
             * (P-1). A cache for the driver's commute screen — each day carries its own frozen
             * price, and that is what anybody books. Null on a draft: no route length yet.
             */
            'seat_price_piastres' => 'integer',
            'driver_share_piastres' => 'integer',
            'max_detour_minutes' => 'integer',
            'max_walk_minutes' => 'integer',
            'audience' => CommuteAudience::class,
            'min_trust_level' => 'integer',
            'allows_custom_pickup' => 'boolean',
            'route_distance_meters' => 'integer',
            'route_duration_seconds' => 'integer',
            'route_fetched_at' => 'datetime',
            'bbox_min_lat' => 'decimal:7',
            'bbox_max_lat' => 'decimal:7',
            'bbox_min_lng' => 'decimal:7',
            'bbox_max_lng' => 'decimal:7',
            'published_at' => 'datetime',
            'paused_at' => 'datetime',
            'intake' => CommuteIntake::class,
            'operation' => CommuteOperation::class,
            'operation_reason' => CommuteOperationReason::class,
            'paused_from' => 'date',
            'pause_fee_piastres' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function drawableRoutePolyline(): ?string
    {
        return DrawableRoad::stored($this->route_polyline, $this->route_fetched_at);
    }

    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'driver_profile_id', 'user_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function corridor(): BelongsTo
    {
        return $this->belongsTo(Corridor::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(CommuteLocation::class);
    }

    /**
     * The commute-wide window: start, end, timezone, how far trips have been generated.
     *
     * ⚠️ Its `days_mask` and `departure_time` are **derived** from {@see weekdaySchedules()} and
     * maintained by `SaveCommuteScheduleAction`. They are kept on this row because search compares
     * the mask inside the query and must not join to do it — but they are a cache, not the source
     * of truth, and writing to them by hand will be overwritten.
     */
    public function schedule(): HasOne
    {
        return $this->hasOne(CommuteSchedule::class);
    }

    /**
     * One row per weekday this commute runs, each with its own departure, promised arrival and
     * capacity (Feature 03 v3). This is the source of truth for when it leaves. What a seat costs
     * is not per weekday any more: it is automatic (PAY-42).
     */
    public function weekdaySchedules(): HasMany
    {
        return $this->hasMany(CommuteWeekdaySchedule::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(CommuteRule::class);
    }

    public function vehicleSchedule(): HasMany
    {
        return $this->hasMany(CommuteVehicleSchedule::class)->orderBy('from_date');
    }

    public function scheduledTrips(): HasMany
    {
        return $this->hasMany(ScheduledTrip::class);
    }

    public function group(): HasOne
    {
        return $this->hasOne(CommuteGroup::class);
    }

    public function seatRequests(): HasMany
    {
        return $this->hasMany(SeatRequest::class);
    }

    /**
     * The Going commute this Return was made from (B3). Null on a Going commute or an unlinked Return.
     */
    public function goingCommute(): BelongsTo
    {
        return $this->belongsTo(self::class, 'return_of_commute_id');
    }

    /**
     * The Return made from this Going commute, while it is a draft, published or paused (B3).
     */
    public function returnCommute(): HasOne
    {
        return $this->hasOne(self::class, 'return_of_commute_id')
            ->whereIn('status', [
                CommuteOfferStatus::Draft->value,
                CommuteOfferStatus::AwaitingVerification->value,
                CommuteOfferStatus::Active->value,
            ])
            ->latest('created_at');
    }

    public function isReturn(): bool
    {
        return $this->direction === CommuteDirection::Return;
    }

    public function isActive(): bool
    {
        return $this->status === CommuteOfferStatus::Active;
    }

    public function drives(): bool
    {
        return $this->isActive() && ($this->operation ?? CommuteOperation::Running) === CommuteOperation::Running;
    }

    public function takesRequests(): bool
    {
        return $this->drives() && ($this->intake ?? CommuteIntake::Open) === CommuteIntake::Open;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeDriving(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), CommuteOfferStatus::Active->value)
            ->where($query->qualifyColumn('operation'), CommuteOperation::Running->value);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeTakingRequests(Builder $query): Builder
    {
        return $query->driving()->where($query->qualifyColumn('intake'), CommuteIntake::Open->value);
    }

    public function acceptsWomenOnly(): bool
    {
        return $this->audience === CommuteAudience::WomenOnly;
    }

    public function runsAc(): bool
    {
        $rules = $this->relationLoaded('rules') ? $this->rules : $this->rules()->get();
        $rule = $rules->first(fn (CommuteRule $rule): bool => $rule->rule_key === CommuteRuleKey::Ac);

        if ($rule !== null) {
            return (bool) $rule->rule_value;
        }

        $vehicle = $this->relationLoaded('vehicle') ? $this->vehicle : $this->vehicle()->first();

        return (bool) $vehicle?->has_ac;
    }

    /**
     * @return array{whoCanRide: string, noSmoking: bool, acOn: bool, quiet: bool, smallBags: bool}
     */
    public function rulesMap(): array
    {
        return RideRules::forOffer($this)->toArray();
    }

    /**
     * @return list<string>
     */
    public function ruleKeys(): array
    {
        $rules = $this->relationLoaded('rules') ? $this->rules : $this->rules()->get();

        $keys = $rules
            ->filter(fn (CommuteRule $rule): bool => $rule->rule_value && $rule->rule_key !== CommuteRuleKey::Ac)
            ->map(fn (CommuteRule $rule): string => $rule->rule_key->value)
            ->values()
            ->all();

        return $this->runsAc() ? [...$keys, CommuteRuleKey::Ac->value] : $keys;
    }
}
