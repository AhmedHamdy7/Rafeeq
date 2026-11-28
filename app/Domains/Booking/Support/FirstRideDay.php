<?php

namespace App\Domains\Booking\Support;

use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;

final readonly class FirstRideDay
{
    private const int LOOKAHEAD_TRIPS = 40;

    public function __construct(public ScheduledTrip $trip, public CarbonImmutable $pickupAt) {}

    public static function find(
        GeoQueryEngine $geo,
        CommuteOffer $offer,
        ?ScheduledTrip $trip,
        ?int $daysMask,
        Coordinate $pickup,
        CarbonImmutable $from,
        int $cutoffMinutes,
    ): ?self {
        $offset = PickupEta::secondsAlong($geo, $offer, $pickup) ?? 0;

        if ($trip !== null) {
            return new self($trip, CarbonImmutable::instance($trip->departure_at)->addSeconds($offset));
        }

        $mask = $daysMask === null ? null : DaysMask::fromBits($daysMask);
        $earliest = $from->addMinutes($cutoffMinutes);

        $candidates = ScheduledTrip::query()
            ->where('commute_offer_id', $offer->id)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', $from->subHours(3))
            ->orderBy('departure_at')
            ->limit(self::LOOKAHEAD_TRIPS)
            ->get();

        foreach ($candidates as $candidate) {
            if ($mask !== null && ! $mask->includesDate($candidate->trip_date)) {
                continue;
            }

            $pickupAt = CarbonImmutable::instance($candidate->departure_at)->addSeconds($offset);

            if ($pickupAt->gt($earliest)) {
                return new self($candidate, $pickupAt);
            }
        }

        return null;
    }
}
