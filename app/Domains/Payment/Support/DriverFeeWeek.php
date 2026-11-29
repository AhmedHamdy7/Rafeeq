<?php

namespace App\Domains\Payment\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\PaymentStatus;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\PricingSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class DriverFeeWeek
{
    /**
     * @param  list<array{tripId: string, date: string, leg: string, riders: list<string>, feePiastres: int, owed: bool}>  $drives
     */
    public function __construct(
        public string $from,
        public string $to,
        public array $drives,
        public int $soFarPiastres,
        public int $upcomingPiastres,
    ) {}

    public static function of(string $driverId, ?string $weekOf = null): self
    {
        $from = $weekOf ?? SettlementWeek::current();
        $to = CarbonImmutable::parse($from, SettlementWeek::TIMEZONE)->addDays(6)->toDateString();

        $rows = DB::table('bookings')
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->join('users', 'users.id', '=', 'bookings.passenger_user_id')
            ->where('bookings.driver_profile_id', $driverId)
            ->whereBetween('scheduled_trips.trip_date', [$from, $to])
            ->whereIn('bookings.status', [BookingStatus::Confirmed->value, BookingStatus::Completed->value, BookingStatus::EndedEarly->value])
            ->orderBy('scheduled_trips.departure_at')
            ->orderBy('bookings.id')
            ->get([
                'bookings.payment_status',
                'bookings.status',
                'bookings.platform_fee_snapshot_piastres',
                'users.public_first_name',
                'scheduled_trips.id as trip_id',
                'scheduled_trips.trip_date',
                'commute_offers.direction',
            ]);

        $drives = [];
        $soFar = 0;
        $upcoming = 0;

        foreach ($rows as $row) {
            $paid = $row->payment_status === PaymentStatus::Paid->value;

            if (! $paid && $row->status !== BookingStatus::Confirmed->value) {
                continue;
            }

            $fee = max(0, (int) $row->platform_fee_snapshot_piastres);
            $paid ? $soFar += $fee : $upcoming += $fee;

            $drives[$row->trip_id] ??= [
                'tripId' => (string) $row->trip_id,
                'date' => CarbonImmutable::parse($row->trip_date)->toDateString(),
                'leg' => $row->direction === CommuteDirection::Return->value ? 'return' : 'going',
                'riders' => [],
                'feePiastres' => 0,
                'owed' => true,
            ];

            $drives[$row->trip_id]['riders'][] = (string) $row->public_first_name;
            $drives[$row->trip_id]['feePiastres'] += $fee;
            $drives[$row->trip_id]['owed'] = $drives[$row->trip_id]['owed'] && $paid;
        }

        return new self($from, $to, array_values($drives), $soFar, $upcoming);
    }

    /**
     * @return array{percent: int, minPiastres: int, perRiderPiastres: int|null}
     */
    public static function rate(string $driverId): array
    {
        $trip = ScheduledTrip::query()
            ->whereIn('commute_offer_id', DB::table('commute_offers')
                ->where('driver_profile_id', $driverId)
                ->where('status', CommuteOfferStatus::Active->value)
                ->select('id'))
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>=', now())
            ->orderBy('departure_at')
            ->first(['commission_piastres', 'pricing_commission_rate_percent', 'pricing_min_commission_piastres']);

        if ($trip === null || $trip->pricing_commission_rate_percent === null) {
            return [
                'percent' => PricingSettings::commissionRatePercent(),
                'minPiastres' => PricingSettings::minCommissionPiastres(),
                'perRiderPiastres' => null,
            ];
        }

        return [
            'percent' => (int) $trip->pricing_commission_rate_percent,
            'minPiastres' => (int) $trip->pricing_min_commission_piastres,
            'perRiderPiastres' => (int) $trip->commission_piastres,
        ];
    }

    public static function stopsDrivingAt(DebtStanding $standing): ?CarbonImmutable
    {
        if ($standing->suspendedAt !== null || ! $standing->isBlocked() || $standing->oldestUnpaidWeekOf === null) {
            return null;
        }

        return SettlementWeek::dueAt(SettlementWeek::shift($standing->oldestUnpaidWeekOf, DebtSettings::weeksBeforeSuspension() - 1));
    }
}
