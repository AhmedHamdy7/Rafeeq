<?php

namespace App\Domains\Payment\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Driver\Support\DriverEarnings;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use Database\Factories\UnpaidRideFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnpaidRide extends Model
{
    /** @use HasFactory<UnpaidRideFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => UnpaidRideStatus::class,
            'amount_piastres' => 'integer',
            'settle_by' => 'datetime',
            'disputed_at' => 'datetime',
            'answer_by' => 'datetime',
            'decided_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function settleBooking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'settle_booking_id');
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_user_id')->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_user_id')->withTrashed();
    }

    protected static function booted(): void
    {
        static::saved(function (self $ride): void {
            $before = $ride->getOriginal('settled_at');

            DriverEarnings::queue(
                (string) $ride->driver_user_id,
                $ride->created_at,
                $ride->settled_at,
                $before instanceof \DateTimeInterface ? $before : null,
            );
        });
    }
}
