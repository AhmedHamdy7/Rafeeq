<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Identity\Models\User;
use Carbon\CarbonImmutable;

final class NearestAlternative
{
    public const array STEPS = [30, 60];

    /**
     * @return array{count: int, arriveByLocal: string|null, leaveAtLocal: string|null, minutesLater: int}|null
     */
    public static function for(User $passenger, SearchCriteria $criteria): ?array
    {
        $base = $criteria->toArray();
        $return = $criteria->direction === CommuteDirection::Return && $criteria->leaveAt !== null;

        if (! $return && $criteria->arrivalWindowEnd === SearchCriteria::DAY_END) {
            return null;
        }

        foreach (self::STEPS as $minutes) {
            $shifted = $base;

            if ($return) {
                $shifted['leaveAt'] = self::later((string) $criteria->leaveAt, $minutes);
            } else {
                $shifted['arrivalWindowStart'] = self::later($criteria->arrivalWindowStart, $minutes);
                $shifted['arrivalWindowEnd'] = self::later($criteria->arrivalWindowEnd, $minutes);
            }

            $count = SearchCounts::count($passenger, $shifted);

            if ($count > 0) {
                return [
                    'count' => $count,
                    'arriveByLocal' => $return ? null : $shifted['arrivalWindowEnd'],
                    'leaveAtLocal' => $return ? $shifted['leaveAt'] : null,
                    'minutesLater' => $minutes,
                ];
            }
        }

        return null;
    }

    private static function later(string $time, int $minutes): string
    {
        $shifted = CarbonImmutable::parse('2000-01-01 '.$time)->addMinutes($minutes);

        return $shifted->isSameDay(CarbonImmutable::parse('2000-01-01')) ? $shifted->format('H:i') : '23:59';
    }
}
