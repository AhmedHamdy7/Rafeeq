<?php

namespace App\Domains\Driver\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Payment\Support\SettlementWeek;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DriverWeekRiders
{
    /**
     * @return array{ridersThisWeek: int, daysMask: int}
     */
    public static function of(string $driverId): array
    {
        $from = SettlementWeek::current();
        $to = SettlementWeek::shift($from, 1);

        $days = DB::table('scheduled_trips')
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->leftJoin('bookings', fn ($join) => $join
                ->on('bookings.scheduled_trip_id', '=', 'scheduled_trips.id')
                ->whereIn('bookings.status', [BookingStatus::Confirmed->value, BookingStatus::Completed->value]))
            ->where('commute_offers.driver_profile_id', $driverId)
            ->where('scheduled_trips.trip_date', '>=', $from)
            ->where('scheduled_trips.trip_date', '<', $to)
            ->whereNotIn('scheduled_trips.status', [ScheduledTripStatus::Cancelled->value, ScheduledTripStatus::Expired->value])
            ->groupBy('scheduled_trips.trip_date')
            ->selectRaw('scheduled_trips.trip_date as day, count(bookings.id) as riders')
            ->get();

        $mask = 0;

        foreach ($days as $day) {
            $mask |= Weekday::of(CarbonImmutable::parse((string) $day->day, SettlementWeek::TIMEZONE))->bit();
        }

        return ['ridersThisWeek' => (int) $days->sum('riders'), 'daysMask' => $mask];
    }
}
