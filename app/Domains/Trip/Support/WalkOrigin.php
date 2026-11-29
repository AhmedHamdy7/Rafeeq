<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Shared\ValueObjects\Coordinate;

final class WalkOrigin
{
    public static function for(Booking $booking, ?CommuteDirection $direction): ?Coordinate
    {
        $saved = self::savedPlace($booking, $direction === CommuteDirection::Return ? UserPlaceKind::Work : UserPlaceKind::Home);

        if ($saved !== null) {
            return $saved;
        }

        $request = $booking->relationLoaded('seatRequest') ? $booking->seatRequest : null;

        return $request === null || $request->origin_lat === null
            ? null
            : new Coordinate((float) $request->origin_lat, (float) $request->origin_lng);
    }

    private static function savedPlace(Booking $booking, UserPlaceKind $kind): ?Coordinate
    {
        if (! $booking->relationLoaded('passenger') || $booking->passenger === null || ! $booking->passenger->relationLoaded('places')) {
            return null;
        }

        $place = $booking->passenger->places->first(fn (UserPlace $place): bool => $place->kind === $kind);

        return $place?->coordinate();
    }
}
