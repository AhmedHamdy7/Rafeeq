<?php

namespace App\Domains\Commute\Support;

use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;

final class DaysLabel
{
    private const array ORDER = [
        DaysMask::SATURDAY => 6,
        DaysMask::SUNDAY => 0,
        DaysMask::MONDAY => 1,
        DaysMask::TUESDAY => 2,
        DaysMask::WEDNESDAY => 3,
        DaysMask::THURSDAY => 4,
        DaysMask::FRIDAY => 5,
    ];

    public static function ofMask(int $mask, ?string $locale = null): string
    {
        $bits = DaysMask::fromBits($mask)->bits();

        if ($bits === []) {
            return '';
        }

        $locale ??= app()->getLocale();
        $names = array_map(fn (int $bit): string => self::dayName($bit, $locale), $bits);
        $positions = array_map(fn (int $bit): int => array_search($bit, array_keys(self::ORDER), true), $bits);
        $contiguous = count($bits) >= 3 && end($positions) - reset($positions) === count($bits) - 1;

        return $contiguous ? $names[0].'–'.end($names) : implode($locale === 'ar' ? '، ' : ', ', $names);
    }

    public static function ofDate(CarbonImmutable $date, ?string $locale = null): string
    {
        return $date->locale($locale ?? app()->getLocale())->isoFormat('ddd D MMM');
    }

    private static function dayName(int $bit, string $locale): string
    {
        return CarbonImmutable::parse('2026-11-29')->addDays(self::ORDER[$bit])->locale($locale)->isoFormat('ddd');
    }
}
