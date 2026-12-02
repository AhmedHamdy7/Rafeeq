<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Enums\CashStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Support\CashSummary;
use App\Domains\Trip\Support\TripPlan;
use Illuminate\Support\Facades\DB;

final readonly class TickCashAction
{
    public function execute(ScheduledTrip $trip, string $bookingId, bool $paid): Booking
    {
        return DB::transaction(function () use ($trip, $bookingId, $paid): Booking {
            $booking = Booking::query()
                ->whereKey($bookingId)
                ->where('scheduled_trip_id', $trip->getKey())
                ->lockForUpdate()
                ->first() ?? throw DomainException::of(ErrorCode::NotFound);

            if (! in_array($booking->status, CashSummary::RODE, true)) {
                throw DomainException::of(ErrorCode::CashNotTickable, fields: ['status' => [strtoupper($booking->status->value)]]);
            }

            $to = $paid ? CashStatus::Paid : CashStatus::Unpaid;

            if ($booking->cash_status === $to) {
                return $booking;
            }

            $booking->forceFill(['cash_status' => $to->value])->save();

            $own = UnpaidRide::query()
                ->where('booking_id', $booking->getKey())
                ->where('status', ($paid ? UnpaidRideStatus::Open : UnpaidRideStatus::Collected)->value)
                ->value('id');

            $paid
                ? UnpaidRide::query()
                    ->where(fn ($query) => $query->where('settle_booking_id', $booking->getKey())->orWhere('booking_id', $booking->getKey()))
                    ->where('status', UnpaidRideStatus::Open->value)
                    ->update(['status' => UnpaidRideStatus::Collected->value, 'settled_at' => now()])
                : UnpaidRide::query()
                    ->where(fn ($query) => $query->where('settle_booking_id', $booking->getKey())->orWhere('booking_id', $booking->getKey()))
                    ->where('status', UnpaidRideStatus::Collected->value)
                    ->update(['status' => UnpaidRideStatus::Open->value, 'settled_at' => null]);

            if (! $paid || $own !== null) {
                OwedRides::refresh((string) $booking->passenger_user_id, (string) $booking->driver_profile_id);
            }

            TripPlan::bump((string) $trip->getKey());

            $changes = CardChanges::of((string) $booking->driver_profile_id, CardKind::Booking, (string) $booking->getKey());

            if ($own !== null) {
                $changes->add((string) $booking->passenger_user_id, CardKind::UnpaidEntry, (string) $own);
            }

            $changes->flush();

            return $booking;
        });
    }
}
