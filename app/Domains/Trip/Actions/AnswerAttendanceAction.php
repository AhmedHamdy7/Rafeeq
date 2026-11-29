<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Actions\CancelBookingAction;
use App\Domains\Booking\Enums\AttendanceAnswer;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Support\TripPlan;
use Illuminate\Support\Facades\DB;

final readonly class AnswerAttendanceAction
{
    public function __construct(private CancelBookingAction $cancel) {}

    public function coming(Booking $booking): Booking
    {
        $this->assertAnswerable($booking);

        return DB::transaction(function () use ($booking): Booking {
            $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->attendance_answer === AttendanceAnswer::Coming) {
                return $locked;
            }

            $locked->forceFill([
                'attendance_answer' => AttendanceAnswer::Coming->value,
                'attendance_answered_at' => now(),
            ])->save();

            TripPlan::bump((string) $locked->scheduled_trip_id);

            CardChanges::of((string) $locked->passenger_user_id, CardKind::Booking, (string) $locked->getKey())
                ->add((string) $locked->driver_profile_id, CardKind::Booking, (string) $locked->getKey())
                ->flush();

            return $locked;
        });
    }

    public function skip(Booking $booking): Booking
    {
        $this->assertAnswerable($booking);

        return DB::transaction(function () use ($booking): Booking {
            $booking->forceFill([
                'attendance_answer' => AttendanceAnswer::Away->value,
                'attendance_answered_at' => now(),
            ])->save();

            return $this->cancel->byPassenger($booking, 'declared_away', code: CancelCode::DeclaredAway);
        });
    }

    private function assertAnswerable(Booking $booking): void
    {
        $trip = ScheduledTrip::query()->whereKey($booking->scheduled_trip_id)->first();

        if ($booking->status !== BookingStatus::Confirmed
            || $trip === null
            || $trip->status !== ScheduledTripStatus::Scheduled
            || $trip->departure_at === null
            || $trip->departure_at->isPast()) {
            throw DomainException::of(ErrorCode::BookingNotCancellable, fields: [
                'status' => [strtoupper($booking->status->value)],
            ]);
        }
    }
}
