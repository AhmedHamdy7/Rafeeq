<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Collection;

final class ChangeTemplate
{
    /**
     * @return Collection<int, CommuteWeekdaySchedule>
     */
    public static function rows(ChangeTerms $terms, CommuteOffer $leg): Collection
    {
        $leg->loadMissing('weekdaySchedules');

        $existing = $leg->weekdaySchedules->sortBy('weekday_bit')->values();
        $model = $existing->first();
        $rows = collect();

        if ($model === null) {
            return $rows;
        }

        foreach (DaysMask::fromBits($terms->newMask($leg))->bits() as $bit) {
            $source = $existing->firstWhere('weekday_bit', $bit);
            $row = ($source ?? $model)->replicate();
            $row->weekday_bit = $bit;

            self::retime($terms, $leg, $row, $source ?? $model);

            $rows->push($row);
        }

        return $rows;
    }

    private static function retime(ChangeTerms $terms, CommuteOffer $leg, CommuteWeekdaySchedule $row, CommuteWeekdaySchedule $from): void
    {
        if ($leg->isReturn()) {
            if ($terms->leaveAt === null) {
                return;
            }

            $old = (string) ($from->promised_departure_time ?? $from->departure_time);
            $shift = ChangeTerms::seconds($terms->leaveAt) - ChangeTerms::seconds($old);
            $row->promised_departure_time = $terms->leaveAt;
            $row->departure_time = $terms->leaveAt;

            if ($from->estimated_arrival_time !== null) {
                $row->estimated_arrival_time = self::clock(ChangeTerms::seconds((string) $from->estimated_arrival_time) + $shift);
            }

            return;
        }

        if ($terms->arriveBy === null || $from->promised_arrival_time === null) {
            return;
        }

        $shift = ChangeTerms::seconds($terms->arriveBy) - ChangeTerms::seconds((string) $from->promised_arrival_time);
        $row->promised_arrival_time = $terms->arriveBy;
        $row->estimated_arrival_time = $terms->arriveBy;
        $row->departure_time = self::clock(ChangeTerms::seconds((string) $from->departure_time) + $shift);
    }

    public static function clock(int $seconds): string
    {
        return gmdate('H:i:s', max(0, min(86_399, $seconds)));
    }
}
