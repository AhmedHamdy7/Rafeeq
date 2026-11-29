<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Shared\ValueObjects\Coordinate;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

final class ReturnOptions
{
    private const int CACHE_SECONDS = 300;

    /**
     * @return array{date: string, sameDriver: ?array{commuteId: string, leaveAtLocal: ?string, pricePiastres: ?int}, count: int, firstLeaveLocal: ?string, minPricePiastres: ?int, covered: ?array{by: string, id: string, driverFirstName: ?string}}|null
     */
    public static function for(string $passengerUserId, CommuteOffer $offer, ?CarbonInterface $date, float $pickupLat, float $pickupLng, float $dropoffLat, float $dropoffLng, ?string $ownRequestId = null): ?array
    {
        if ($offer->direction === CommuteDirection::Return || $date === null) {
            return null;
        }

        $day = $date->toDateString();
        $key = 'return-options:'.Geohash::encode(new Coordinate($dropoffLat, $dropoffLng), 6).':'.Geohash::encode(new Coordinate($pickupLat, $pickupLng), 6).':'.$day;

        $supply = Cache::remember($key, self::CACHE_SECONDS, fn (): array => self::supply($day, $pickupLat, $pickupLng, $dropoffLat, $dropoffLng));

        $linked = $offer->returnCommute()->where('status', CommuteOfferStatus::Active->value)->first();
        $sameDriver = null;

        if ($linked !== null) {
            $trip = ScheduledTrip::query()->where('commute_offer_id', $linked->id)->where('trip_date', $day)->first();

            if ($trip !== null) {
                $sameDriver = [
                    'commuteId' => (string) $linked->id,
                    'leaveAtLocal' => $trip->departure_local?->format('H:i'),
                    'pricePiastres' => $trip->seat_price_piastres === null ? null : (int) $trip->seat_price_piastres,
                ];
            }
        }

        return [
            'date' => $day,
            'sameDriver' => $sameDriver,
            'count' => $supply['count'],
            'firstLeaveLocal' => $supply['firstLeaveLocal'],
            'minPricePiastres' => $supply['minPricePiastres'],
            'covered' => self::covered($passengerUserId, $day, $ownRequestId),
        ];
    }

    /**
     * @return array{count: int, firstLeaveLocal: ?string, minPricePiastres: ?int}
     */
    private static function supply(string $day, float $pickupLat, float $pickupLng, float $dropoffLat, float $dropoffLng): array
    {
        $rows = ScheduledTrip::query()
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->where('scheduled_trips.trip_date', $day)
            ->where('scheduled_trips.status', ScheduledTripStatus::Scheduled->value)
            ->where('commute_offers.direction', CommuteDirection::Return->value)
            ->where('commute_offers.status', CommuteOfferStatus::Active->value)
            ->where('commute_offers.intake', CommuteIntake::Open->value)
            ->where('commute_offers.operation', CommuteOperation::Running->value)
            ->where('commute_offers.bbox_min_lat', '<=', min($pickupLat, $dropoffLat))
            ->where('commute_offers.bbox_max_lat', '>=', max($pickupLat, $dropoffLat))
            ->where('commute_offers.bbox_min_lng', '<=', min($pickupLng, $dropoffLng))
            ->where('commute_offers.bbox_max_lng', '>=', max($pickupLng, $dropoffLng))
            ->orderBy('scheduled_trips.departure_at')
            ->limit(50)
            ->get(['scheduled_trips.departure_local', 'scheduled_trips.seat_price_piastres']);

        return [
            'count' => $rows->count(),
            'firstLeaveLocal' => $rows->first()?->departure_local?->format('H:i'),
            'minPricePiastres' => $rows->min('seat_price_piastres') === null ? null : (int) $rows->min('seat_price_piastres'),
        ];
    }

    /**
     * @return array{by: string, id: string, driverFirstName: ?string}|null
     */
    private static function covered(string $passengerUserId, string $day, ?string $ownRequestId): ?array
    {
        $returnTrips = ScheduledTrip::query()
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->where('scheduled_trips.trip_date', $day)
            ->where('commute_offers.direction', CommuteDirection::Return->value)
            ->select('scheduled_trips.id');

        $booking = Booking::query()
            ->with('scheduledTrip.commuteOffer.driverProfile.user')
            ->where('passenger_user_id', $passengerUserId)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trip_id', $returnTrips)
            ->first();

        if ($booking !== null) {
            return ['by' => 'booking', 'id' => (string) $booking->id, 'driverFirstName' => $booking->scheduledTrip?->commuteOffer?->driverProfile?->user?->public_first_name];
        }

        $request = SeatRequest::query()
            ->with('commuteOffer.driverProfile.user')
            ->where('passenger_user_id', $passengerUserId)
            ->when($ownRequestId !== null, fn ($query) => $query->whereKeyNot($ownRequestId))
            ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Waitlisted->value, SeatRequestStatus::Counteroffered->value])
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('direction', CommuteDirection::Return->value)->select('id'))
            ->where(fn ($query) => $query->whereNull('scheduled_trip_id')->orWhereIn('scheduled_trip_id', $returnTrips))
            ->first();

        if ($request !== null) {
            return ['by' => 'seat_request', 'id' => (string) $request->id, 'driverFirstName' => $request->commuteOffer?->driverProfile?->user?->public_first_name];
        }

        $watch = CommuteDemand::query()
            ->where('passenger_user_id', $passengerUserId)
            ->where('status', CommuteDemandStatus::Active->value)
            ->where('direction', CommuteDirection::Return->value)
            ->first(['id']);

        return $watch === null ? null : ['by' => 'watch', 'id' => (string) $watch->id, 'driverFirstName' => null];
    }
}
