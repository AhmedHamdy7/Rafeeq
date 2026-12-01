<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\AttendanceAnswer;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use App\Http\Resources\JourneyCard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class TripPlan
{
    private const int SAME_STOP_METERS = 40;

    private const int CACHE_SECONDS = 86_400;

    public static function bump(string $scheduledTripId): void
    {
        ScheduledTrip::query()->whereKey($scheduledTripId)->increment('plan_version');
    }

    /**
     * @return array<string, mixed>
     */
    public static function for(ScheduledTrip $trip): array
    {
        $plan = Cache::remember(
            self::key($trip),
            self::CACHE_SECONDS,
            fn (): array => self::build($trip),
        );

        $leaveAt = CarbonImmutable::parse($plan['leaveAt']);

        $plan['stops'] = self::doneNow($trip, $plan['stops']);

        return [
            ...$plan,
            'leaveInMinutes' => (int) max(0, round(CarbonImmutable::now()->diffInMinutes($leaveAt, absolute: false))),
            'cardState' => [
                'status' => $trip->status,
                'isToday' => $trip->trip_date->toDateString() === CarbonImmutable::now(EveningCheck::TIMEZONE)->toDateString(),
                'updatedAt' => $trip->updated_at,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $stops
     * @return list<array<string, mixed>>
     */
    private static function doneNow(ScheduledTrip $trip, array $stops): array
    {
        $reached = NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->whereNotNull('reached_at')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->flip();
        $started = $trip->tripSession?->started_at !== null;

        $hints = $stops === [] ? [] : [$stops[0]['label'] ?? null, $stops[array_key_last($stops)]['label'] ?? null];

        foreach ($stops as $index => $stop) {
            $stops[$index]['shortLabel'] = ShortLabel::of($stop['label'] ?? null, $hints);
            $ids = $stop['stopIds'] ?? [];
            $stops[$index]['done'] = ($stop['kind'] === 'start' && $started)
                || ($ids !== [] && collect($ids)->every(fn (string $id): bool => $reached->has($id)));
        }

        return $stops;
    }

    public static function key(ScheduledTrip $trip): string
    {
        return "trip-plan:v2:{$trip->getKey()}:{$trip->plan_version}:{$trip->itinerary_version}";
    }

    /**
     * @return array<string, mixed>
     */
    private static function build(ScheduledTrip $trip): array
    {
        $trip->loadMissing(['commuteSchedule', 'commuteOffer']);

        $stops = app(BuildNavigationItineraryAction::class)->forTrip($trip);

        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->with(['passenger', 'seatRequest'])
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $owedFrom = self::owedFrom($bookings);
        $late = (int) $trip->running_late_minutes;
        $leaveAt = RideDayTimes::driverStart($trip) ?? CarbonImmutable::now();

        $planStops = self::stops($stops, $bookings, $owedFrom, $late);
        $money = self::money($bookings);

        $end = end($planStops);
        $arriveBy = $trip->promised_arrival_at !== null
            ? CarbonImmutable::instance($trip->promised_arrival_at)
            : ($end === false || $end['plannedAt'] === null ? null : CarbonImmutable::parse($end['plannedAt']));

        return [
            'tripId' => (string) $trip->getKey(),
            'leg' => self::leg($trip),
            'leaveAt' => $leaveAt->toIso8601String(),
            'leaveAtLocal' => RideDayTimes::local($trip, $leaveAt),
            'runningLateMinutes' => $late,
            'traffic' => self::traffic($trip),
            'stops' => array_map(fn (array $stop): array => array_diff_key($stop, ['point' => true]), $planStops),
            'arriveByLocal' => RideDayTimes::local($trip, $arriveBy),
            ...$money,
            'next' => self::next($trip),
            'skipped' => self::skipped($trip),
            'googleMapsUrl' => DirectionsLink::forStops(array_map(fn (array $stop): Coordinate => $stop['point'], $planStops))->url,
            'planVersion' => (int) $trip->plan_version,
        ];
    }

    /**
     * @param  Collection<string, Booking>  $bookings
     * @return array{collectPiastres: int, seatsCollectPiastres: int, keepPiastres: int, feePiastres: int, owedPiastres: int}
     */
    public static function money(Collection $bookings): array
    {
        $seats = (int) $bookings->sum(fn (Booking $booking): int => (int) $booking->price_snapshot_piastres);
        $share = (int) $bookings->sum(fn (Booking $booking): int => (int) $booking->driver_amount_snapshot_piastres);
        $feeLines = (int) $bookings->sum(fn (Booking $booking): int => (int) $booking->fee_line_piastres);
        $owed = (int) $bookings->sum(fn (Booking $booking): int => (int) $booking->owed_rides_piastres);

        return [
            'collectPiastres' => max(0, $seats + $feeLines + $owed),
            'seatsCollectPiastres' => $seats,
            'keepPiastres' => $share + $owed,
            'feePiastres' => $seats - $share,
            'owedPiastres' => $owed,
        ];
    }

    public static function amountToPay(Booking $booking): int
    {
        return max(0, (int) $booking->price_snapshot_piastres + (int) $booking->fee_line_piastres + (int) $booking->owed_rides_piastres);
    }

    /**
     * @param  Collection<string, Booking>  $bookings
     * @return array<string, string>
     */
    private static function owedFrom(Collection $bookings): array
    {
        $owing = $bookings->filter(fn (Booking $booking): bool => (int) $booking->owed_rides_piastres > 0)->keys();

        if ($owing->isEmpty()) {
            return [];
        }

        return UnpaidRide::query()
            ->whereIn('unpaid_rides.settle_booking_id', $owing->all())
            ->where('unpaid_rides.status', UnpaidRideStatus::Open->value)
            ->join('bookings', 'bookings.id', '=', 'unpaid_rides.booking_id')
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->groupBy('unpaid_rides.settle_booking_id')
            ->selectRaw('unpaid_rides.settle_booking_id as settle_booking_id, MIN(scheduled_trips.trip_date) as owed_from')
            ->pluck('owed_from', 'settle_booking_id')
            ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
            ->all();
    }

    /**
     * @param  Collection<int, NavigationStop>  $stops
     * @param  Collection<string, Booking>  $bookings
     * @param  array<string, string>  $owedFrom
     * @return list<array<string, mixed>>
     */
    private static function stops(Collection $stops, Collection $bookings, array $owedFrom, int $late): array
    {
        $plan = [];

        foreach ($stops as $stop) {
            $kind = match ($stop->kind) {
                NavigationStopKind::DriverStart => 'start',
                NavigationStopKind::PassengerPickup => 'pickup',
                NavigationStopKind::PassengerDropoff => 'dropoff',
                NavigationStopKind::DriverEnd => 'end',
            };

            $point = new Coordinate((float) $stop->lat, (float) $stop->lng);
            $planned = $stop->eta_at === null ? null : CarbonImmutable::instance($stop->eta_at)->addMinutes($late);
            $last = array_key_last($plan);

            $merges = $last !== null
                && ($plan[$last]['kind'] === $kind || ($kind === 'end' && $plan[$last]['kind'] === 'dropoff') || ($kind === 'dropoff' && $plan[$last]['kind'] === 'end'))
                && Haversine::between($plan[$last]['point'], $point)->metres <= self::SAME_STOP_METERS;

            if (! $merges) {
                $plan[] = [
                    'kind' => $kind,
                    'label' => $stop->label,
                    'lat' => (float) $stop->lat,
                    'lng' => (float) $stop->lng,
                    'plannedAt' => $planned?->toIso8601String(),
                    'plannedLocal' => $planned === null ? null : $planned->setTimezone(EveningCheck::TIMEZONE)->format('Y-m-d H:i:s'),
                    'done' => $stop->reached_at !== null,
                    'stopIds' => [(string) $stop->getKey()],
                    'riders' => [],
                    'point' => $point,
                ];
                $last = array_key_last($plan);
            } else {
                $plan[$last]['done'] = $plan[$last]['done'] && $stop->reached_at !== null;
                $plan[$last]['stopIds'][] = (string) $stop->getKey();

                if ($kind === 'end') {
                    $plan[$last]['kind'] = 'end';
                    $plan[$last]['label'] = $stop->label ?? $plan[$last]['label'];
                }
            }

            if ($stop->kind !== NavigationStopKind::PassengerPickup) {
                continue;
            }

            $booking = $bookings->get((string) $stop->booking_id);

            if ($booking === null) {
                continue;
            }

            $plan[$last]['riders'][] = [
                'bookingId' => (string) $booking->getKey(),
                'firstName' => $booking->passenger?->public_first_name,
                'commitment' => $booking->seatRequest?->commitment->value,
                'attendance' => $booking->attendance_answer === AttendanceAnswer::Coming ? 'coming' : 'no_answer',
                'seatsReserved' => (int) $booking->seats_reserved,
                'collectPiastres' => self::amountToPay($booking),
                'owedPiastres' => (int) $booking->owed_rides_piastres,
                'owedFromDate' => $owedFrom[(string) $booking->getKey()] ?? null,
            ];
        }

        return $plan;
    }

    /**
     * Riders who can't come on this run (TCantCome): she answered "away" for the day, or cancelled her
     * seat on the day itself. Her stop stays on the plan; this says whose it was and that it is skipped.
     *
     * @return list<array{bookingId: string, firstName: string|null, label: string|null, lat: float|null, lng: float|null, plannedLocal: string|null}>
     */
    private static function skipped(ScheduledTrip $trip): array
    {
        $date = $trip->trip_date->toDateString();

        return Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where(fn ($query) => $query
                ->where(fn ($away) => $away->where('status', BookingStatus::Confirmed->value)->where('attendance_answer', AttendanceAnswer::Away->value))
                ->orWhere('status', BookingStatus::CancelledByPassenger->value))
            ->with('passenger')
            ->orderBy('id')
            ->get()
            ->filter(fn (Booking $booking): bool => $booking->attendance_answer === AttendanceAnswer::Away
                || $booking->cancelled_at?->setTimezone(EveningCheck::TIMEZONE)->toDateString() === $date)
            ->map(fn (Booking $booking): array => [
                'bookingId' => (string) $booking->getKey(),
                'firstName' => $booking->passenger?->public_first_name,
                'label' => $booking->pickup_label,
                'lat' => $booking->pickup_lat === null ? null : (float) $booking->pickup_lat,
                'lng' => $booking->pickup_lng === null ? null : (float) $booking->pickup_lng,
                'plannedLocal' => $booking->agreed_pickup_at === null ? null : CarbonImmutable::instance($booking->agreed_pickup_at)->setTimezone(EveningCheck::TIMEZONE)->format('Y-m-d H:i:s'),
            ])
            ->values()
            ->all();
    }

    private static function leg(ScheduledTrip $trip): string
    {
        return $trip->commuteOffer?->direction === CommuteDirection::Return ? 'return' : 'going';
    }

    private static function traffic(ScheduledTrip $trip): string
    {
        $leaveBy = Cache::get("driver-home:leave-by:{$trip->getKey()}");

        return is_string($leaveBy) && $trip->departure_at !== null && CarbonImmutable::parse($leaveBy)->lessThan($trip->departure_at)
            ? 'heavy'
            : 'normal';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function next(ScheduledTrip $trip): ?array
    {
        if ($trip->departure_at === null || $trip->commuteOffer === null) {
            return null;
        }

        $next = ScheduledTrip::query()
            ->whereIn('commute_offer_id', fn ($query) => $query->select('id')->from('commute_offers')->where('driver_profile_id', $trip->commuteOffer->driver_profile_id))
            ->where('trip_date', $trip->trip_date->toDateString())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', $trip->departure_at)
            ->whereKeyNot($trip->getKey())
            ->whereHas('bookings', fn ($query) => $query->where('status', BookingStatus::Confirmed->value))
            ->with(['commuteOffer.locations', 'bookings' => fn ($query) => $query->where('status', BookingStatus::Confirmed->value)->with('passenger')])
            ->orderBy('departure_at')
            ->first();

        if ($next === null) {
            return null;
        }

        $leaveAt = RideDayTimes::driverStart($next);

        return [
            'tripId' => (string) $next->getKey(),
            'leg' => self::leg($next),
            'leaveAtLocal' => RideDayTimes::local($next, $leaveAt),
            'fromLabel' => JourneyCard::route($next->commuteOffer)['originLabel'],
            'riders' => $next->bookings->map(fn (Booking $booking): ?string => $booking->passenger?->public_first_name)->filter()->values()->all(),
        ];
    }
}
