<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Support\BookingRules;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;

final class FirstTrips
{
    private const int COUNT = 3;

    private const int HORIZON_DAYS = 28;

    /**
     * @return array{dates: list<string>, skipped: ?string}
     */
    public static function for(CommuteOffer $offer): array
    {
        $schedule = $offer->relationLoaded('schedule') ? $offer->schedule : $offer->schedule()->first();

        if ($schedule === null || (int) $schedule->days_mask === 0) {
            return ['dates' => [], 'skipped' => null];
        }

        $timezone = (string) ($schedule->timezone ?: 'Africa/Cairo');
        $days = $offer->relationLoaded('weekdaySchedules') ? $offer->weekdaySchedules : $offer->weekdaySchedules()->get();
        $mask = DaysMask::fromBits((int) $schedule->days_mask);
        $earliest = CarbonImmutable::now()->addHours(BookingRules::firstTripMinHours());

        $date = CarbonImmutable::parse($schedule->start_date->toDateString(), $timezone);
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $date = $date->lt($today) ? $today : $date;

        $dates = [];
        $skipped = null;

        for ($i = 0; $i < self::HORIZON_DAYS && count($dates) < self::COUNT; $i++, $date = $date->addDay()) {
            if ($schedule->end_date !== null && $date->toDateString() > $schedule->end_date->toDateString()) {
                break;
            }

            $bit = DaysMask::bitForDate($date);

            if (! $mask->includes($bit)) {
                continue;
            }

            $time = (string) ($days->firstWhere('weekday_bit', $bit)?->departure_time ?? $schedule->departure_time ?? '00:00:00');
            $leaves = CarbonImmutable::parse($date->toDateString().' '.$time, $timezone);

            if ($leaves->lt($earliest)) {
                $skipped ??= $date->toDateString();

                continue;
            }

            $dates[] = $date->toDateString();
        }

        return ['dates' => $dates, 'skipped' => $skipped];
    }
}
