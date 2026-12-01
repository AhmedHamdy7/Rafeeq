<?php

namespace App\Domains\Booking\Models;

use App\Domains\Booking\Enums\AttendanceAnswer;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CashStatus;
use App\Domains\Booking\Enums\PaymentStatus;
use App\Domains\Booking\Enums\PaymentType;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Geo\Models\Place;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Conversation;
use App\Domains\Payment\Models\Payment;
use App\Domains\Rating\Models\Rating;
use App\Domains\Shared\Casts\SpatialPoint;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\MemberWarning;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Bible §Part 2, "أخطر عملية في النظام": every approval that creates one of
 * these must run inside `DB::transaction` with `ScheduledTrip::lockForUpdate()`
 * — enforced in the approval Action (Phase 7), not here.
 */
#[Fillable([
    'scheduled_trip_id', 'passenger_user_id', 'driver_profile_id', 'commute_group_id',
    'seat_request_id', 'seats_reserved', 'price_snapshot_piastres', 'platform_fee_snapshot_piastres',
    'driver_amount_snapshot_piastres', 'payment_type', 'pickup_place_id', 'pickup_point',
])]
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, HasUlids;

    protected $attributes = [
        'cash_status' => 'unknown',
        'owed_rides_piastres' => 0,
    ];

    protected function casts(): array
    {
        return [
            'seats_reserved' => 'integer',
            'vehicle_changed_at' => 'datetime',
            'price_snapshot_piastres' => 'integer',
            'platform_fee_snapshot_piastres' => 'integer',
            'driver_amount_snapshot_piastres' => 'integer',
            'payment_type' => PaymentType::class,
            'payment_status' => PaymentStatus::class,
            'status' => BookingStatus::class,

            /*
             * The pickup and drop-off as agreed for THIS day, snapshotted when the booking was
             * created (Feature 03 v5 §5). Not fillable: they are copied from a seat request whose
             * points the server resolved and validated, and a mass-assignable pickup would let a
             * client move the place somebody is standing.
             */
            'pickup_point' => SpatialPoint::class,
            'agreed_pickup_at' => 'datetime',
            'pickup_lat' => 'decimal:7',
            'pickup_lng' => 'decimal:7',
            'dropoff_point' => SpatialPoint::class,
            'dropoff_lat' => 'decimal:7',
            'dropoff_lng' => 'decimal:7',
            'cancelled_at' => 'datetime',
            'outcome_seen_at' => 'datetime',
            'rating_prompted_at' => 'datetime',
            'rating_prompt_dismissed_at' => 'datetime',
            'early_drop_asked_at' => 'datetime',
            'cancellation_fee_piastres' => 'integer',
            // The passenger's debt riding on this ride, beside the fare (PAY-16). Not fillable:
            // the ledger keeps it — see FeeLines.
            'fee_line_piastres' => 'integer',
            'attendance_answer' => AttendanceAnswer::class,
            'attendance_answered_at' => 'datetime',
            'evening_check_sent_at' => 'datetime',
            'leave_now_sent_at' => 'datetime',
            'cash_status' => CashStatus::class,
            'owed_rides_piastres' => 'integer',
        ];
    }

    public function scheduledTrip(): BelongsTo
    {
        return $this->belongsTo(ScheduledTrip::class);
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_user_id')->withTrashed();
    }

    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'driver_profile_id', 'user_id');
    }

    public function commuteGroup(): BelongsTo
    {
        return $this->belongsTo(CommuteGroup::class);
    }

    public function seatRequest(): BelongsTo
    {
        return $this->belongsTo(SeatRequest::class);
    }

    public function pickupPlace(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'pickup_place_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(BookingEvent::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function attendance(): HasOne
    {
        return $this->hasOne(Attendance::class);
    }

    public function memberWarnings(): HasMany
    {
        return $this->hasMany(MemberWarning::class);
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(Rating::class);
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class);
    }

    public function isActive(): bool
    {
        return ! $this->status->isTerminal();
    }
}
