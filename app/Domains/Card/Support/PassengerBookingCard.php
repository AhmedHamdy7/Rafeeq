<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Support\ChangedRide;
use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Rating\Actions\SubmitRatingAction;
use App\Http\Resources\HerBookingChanges;
use App\Http\Resources\HomeJourney;
use Carbon\CarbonImmutable;

final class PassengerBookingCard
{
    private const string TIMEZONE = 'Africa/Cairo';

    public static function for(Booking $booking): Card
    {
        $trip = $booking->scheduledTrip;
        $unpaid = HerBookingChanges::unpaidRide($booking);

        if ($unpaid !== null && $unpaid->status === UnpaidRideStatus::Open && $unpaid->disputed_at === null) {
            return new Card(CardTag::NeedsYou, PassengerCardReason::UnpaidReported, 3, null, CardPriority::NEEDS_YOU, $unpaid->updated_at);
        }

        if ($unpaid !== null && in_array($unpaid->status, [UnpaidRideStatus::Open, UnpaidRideStatus::OnHold], true)) {
            return new Card(CardTag::Waiting, PassengerCardReason::UnpaidReported, 3, CardStep::Checking, CardPriority::WAITING, $unpaid->updated_at);
        }

        $phase = self::phase($booking);
        $isToday = $trip?->trip_date?->toDateString() === CarbonImmutable::now(self::TIMEZONE)->toDateString();

        if ($booking->status === BookingStatus::Confirmed && $booking->vehicle_changed_at !== null && $phase === BookingCardState::PHASE_SCHEDULED && ! $isToday) {
            return new Card(CardTag::Booked, PassengerCardReason::NewCar, 1, null, CardPriority::BOOKED, $booking->vehicle_changed_at);
        }

        return BookingCardState::forPassenger(
            $booking->status,
            $phase,
            isToday: $isToday,
            disputeOpen: self::disputeOpen($booking),
            displacement: ChangedRide::displacement($booking),
            updatedAt: $booking->updated_at,
            pausing: ChangedRide::pausedFrom($booking, $trip?->commuteOffer) !== null,
        );
    }

    private static function phase(Booking $booking): string
    {
        $trip = $booking->scheduledTrip;

        if ($booking->status !== BookingStatus::Confirmed || $trip === null) {
            return BookingCardState::PHASE_SCHEDULED;
        }

        $mayBeUnderWay = (int) $trip->running_late_minutes > 0
            || $trip->departure_at->lte(now())
            || $trip->tripSession !== null;

        return $mayBeUnderWay
            ? HomeJourney::for($booking, app(SubmitRatingAction::class), (string) $booking->passenger_user_id)->phase()
            : BookingCardState::PHASE_SCHEDULED;
    }

    private static function disputeOpen(Booking $booking): bool
    {
        if ($booking->status !== BookingStatus::NoShow) {
            return false;
        }

        $attendance = $booking->attendance;

        return $attendance !== null && $attendance->disputed_at !== null && $attendance->dispute_resolution === null;
    }
}
