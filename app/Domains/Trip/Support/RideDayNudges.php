<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;

final class RideDayNudges
{
    public static function booking(Booking $booking): void
    {
        CardChanges::of((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey())
            ->add((string) $booking->driver_profile_id, CardKind::Drive, (string) $booking->scheduled_trip_id)
            ->flush();
    }

    public static function trip(string $scheduledTripId): void
    {
        $changes = new CardChanges;

        Booking::query()
            ->where('scheduled_trip_id', $scheduledTripId)
            ->get(['id', 'passenger_user_id'])
            ->each(fn (Booking $booking) => $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey()));

        $changes->flush();
    }
}
