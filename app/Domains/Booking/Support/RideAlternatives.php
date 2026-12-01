<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;

final class RideAlternatives
{
    private const int WINDOW_MINUTES = 60;

    /**
     * @return array{count: int, aroundLocal: ?string, date: ?string, earliestDepartureLocal: ?string, latestDepartureLocal: ?string}
     */
    public static function forRequest(SeatRequest $request): array
    {
        $request->loadMissing('commuteOffer');
        $day = $request->scheduledTrip;

        if ($day === null) {
            $mask = $request->requested_days_mask === null ? null : DaysMask::fromBits((int) $request->requested_days_mask);

            $day = ScheduledTrip::query()
                ->where('commute_offer_id', $request->commute_offer_id)
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now())
                ->orderBy('departure_at')
                ->limit(14)
                ->get()
                ->first(fn (ScheduledTrip $trip): bool => $mask === null || $mask->includesDate($trip->trip_date));
        }

        return self::for($request, $day);
    }

    /**
     * @return array{count: int, aroundLocal: ?string, date: ?string, earliestDepartureLocal: ?string, latestDepartureLocal: ?string}
     */
    public static function for(SeatRequest $request, ?ScheduledTrip $day): array
    {
        if ($day === null || $request->requested_pickup_lat === null || $request->requested_dropoff_lat === null) {
            return ['count' => 0, 'aroundLocal' => null, 'date' => null, 'earliestDepartureLocal' => null, 'latestDepartureLocal' => null];
        }

        $departure = CarbonImmutable::instance($day->departure_at);
        $pickup = [(float) $request->requested_pickup_lat, (float) $request->requested_pickup_lng];
        $dropoff = [(float) $request->requested_dropoff_lat, (float) $request->requested_dropoff_lng];

        $rows = ScheduledTrip::query()
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->where('scheduled_trips.trip_date', $day->trip_date->toDateString())
            ->where('scheduled_trips.status', ScheduledTripStatus::Scheduled->value)
            ->whereBetween('scheduled_trips.departure_at', [$departure->subMinutes(self::WINDOW_MINUTES), $departure->addMinutes(self::WINDOW_MINUTES)])
            ->where('scheduled_trips.commute_offer_id', '!=', $request->commute_offer_id)
            ->where('commute_offers.driver_profile_id', '!=', $request->passenger_user_id)
            ->where('commute_offers.status', CommuteOfferStatus::Active->value)
            ->where('commute_offers.intake', CommuteIntake::Open->value)
            ->where('commute_offers.operation', CommuteOperation::Running->value)
            ->where('commute_offers.direction', $request->commuteOffer?->direction->value)
            ->where('commute_offers.bbox_min_lat', '<=', min($pickup[0], $dropoff[0]))
            ->where('commute_offers.bbox_max_lat', '>=', max($pickup[0], $dropoff[0]))
            ->where('commute_offers.bbox_min_lng', '<=', min($pickup[1], $dropoff[1]))
            ->where('commute_offers.bbox_max_lng', '>=', max($pickup[1], $dropoff[1]))
            ->orderBy('scheduled_trips.departure_at')
            ->limit(20)
            ->get(['scheduled_trips.departure_local']);

        return [
            'count' => $rows->count(),
            'aroundLocal' => $rows->first()?->departure_local?->format('H:i'),
            'date' => $day->trip_date->toDateString(),
            'earliestDepartureLocal' => $rows->first()?->departure_local?->format('H:i'),
            'latestDepartureLocal' => $rows->last()?->departure_local?->format('H:i'),
        ];
    }
}
