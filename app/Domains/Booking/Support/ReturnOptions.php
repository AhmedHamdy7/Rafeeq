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
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Shared\ValueObjects\Coordinate;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
            ->where('passenger_user_id', $passengerUserId)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trip_id', $returnTrips)
            ->selectRaw("'booking' as covered_by, bookings.id as covered_id, bookings.driver_profile_id as driver_id, 1 as priority");

        $request = SeatRequest::query()
            ->where('passenger_user_id', $passengerUserId)
            ->when($ownRequestId !== null, fn ($query) => $query->whereKeyNot($ownRequestId))
            ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Waitlisted->value, SeatRequestStatus::Counteroffered->value])
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('direction', CommuteDirection::Return->value)->select('id'))
            ->where(fn ($query) => $query->whereNull('scheduled_trip_id')->orWhereIn('scheduled_trip_id', $returnTrips))
            ->selectRaw("'seat_request' as covered_by, seat_requests.id as covered_id, (select driver_profile_id from commute_offers where commute_offers.id = seat_requests.commute_offer_id) as driver_id, 2 as priority");

        $watch = CommuteDemand::query()
            ->where('passenger_user_id', $passengerUserId)
            ->where('status', CommuteDemandStatus::Active->value)
            ->where('direction', CommuteDirection::Return->value)
            ->selectRaw("'watch' as covered_by, commute_demands.id as covered_id, null as driver_id, 3 as priority");

        $first = DB::query()
            ->fromSub($booking->toBase()->limit(1)->unionAll($request->toBase()->limit(1))->unionAll($watch->toBase()->limit(1)), 'covered')
            ->orderBy('priority')
            ->first();

        if ($first === null) {
            return null;
        }

        $driver = $first->driver_id === null ? null : User::query()->find($first->driver_id, ['id', 'public_first_name']);

        return [
            'by' => (string) $first->covered_by,
            'id' => (string) $first->covered_id,
            'driverFirstName' => $driver?->public_first_name,
        ];
    }
}
