<?php

namespace App\Domains\Matching\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\DaysMask;

final class FlippedRide
{
    /**
     * @param  array{kind: string, id: string}  $from
     */
    public static function criteria(User $passenger, array $from): SearchCriteria
    {
        $request = $from['kind'] === 'booking'
            ? Booking::query()->where('passenger_user_id', $passenger->id)->whereKey($from['id'])->with(['seatRequest', 'scheduledTrip'])->first()
            : SeatRequest::query()->where('passenger_user_id', $passenger->id)->whereKey($from['id'])->with('scheduledTrip')->first();

        if ($request === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $seatRequest = $request instanceof Booking ? $request->seatRequest : $request;
        $commuteId = $request instanceof Booking ? $request->scheduledTrip?->commute_offer_id : $request->commute_offer_id;
        $ends = CommuteLocation::query()->where('commute_offer_id', $commuteId)->get(['type', 'lat', 'lng']);

        $dropoff = $request instanceof Booking && $request->dropoff_lat !== null
            ? [(float) $request->dropoff_lat, (float) $request->dropoff_lng]
            : ($seatRequest?->requested_dropoff_lat !== null
                ? [(float) $seatRequest->requested_dropoff_lat, (float) $seatRequest->requested_dropoff_lng]
                : self::end($ends, CommuteLocationType::Destination));

        $pickup = $seatRequest?->origin_lat !== null
            ? [(float) $seatRequest->origin_lat, (float) $seatRequest->origin_lng]
            : ($request instanceof Booking && $request->pickup_lat !== null
                ? [(float) $request->pickup_lat, (float) $request->pickup_lng]
                : self::end($ends, CommuteLocationType::Origin));

        if ($dropoff === null || $pickup === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $trip = $request->scheduledTrip;
        $mask = $seatRequest?->requested_days_mask ?? ($trip === null ? DaysMask::weekdaysSunToThu()->value : DaysMask::bitForDate($trip->trip_date));

        return SearchCriteria::fromArray([
            'origin' => ['lat' => $dropoff[0], 'lng' => $dropoff[1]],
            'destination' => ['lat' => $pickup[0], 'lng' => $pickup[1]],
            'daysMask' => (int) $mask,
            'direction' => 'return',
        ]);
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private static function end($locations, CommuteLocationType $type): ?array
    {
        $location = $locations->first(fn (CommuteLocation $location): bool => $location->type === $type);

        return $location === null ? null : [(float) $location->lat, (float) $location->lng];
    }
}
