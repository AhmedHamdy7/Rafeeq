<?php

namespace App\Domains\Shared\Enums;

use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonInterface;

enum Weekday: string
{
    case Sat = 'sat';
    case Sun = 'sun';
    case Mon = 'mon';
    case Tue = 'tue';
    case Wed = 'wed';
    case Thu = 'thu';
    case Fri = 'fri';

    public static function of(CarbonInterface $date): self
    {
        return match ($date->dayOfWeek) {
            6 => self::Sat,
            0 => self::Sun,
            1 => self::Mon,
            2 => self::Tue,
            3 => self::Wed,
            4 => self::Thu,
            5 => self::Fri,
        };
    }

    /**
     * @return list<self>
     */
    public static function inMask(?int $mask): array
    {
        if ($mask === null) {
            return [];
        }

        $days = DaysMask::fromBits($mask);

        return array_values(array_filter(self::cases(), fn (self $day): bool => $days->includes($day->bit())));
    }

    /**
     * @param  iterable<self>  $days
     */
    public static function mask(iterable $days): int
    {
        $mask = 0;

        foreach ($days as $day) {
            $mask |= $day->bit();
        }

        return $mask;
    }

    public function bit(): int
    {
        return match ($this) {
            self::Sat => DaysMask::SATURDAY,
            self::Sun => DaysMask::SUNDAY,
            self::Mon => DaysMask::MONDAY,
            self::Tue => DaysMask::TUESDAY,
            self::Wed => DaysMask::WEDNESDAY,
            self::Thu => DaysMask::THURSDAY,
            self::Fri => DaysMask::FRIDAY,
        };
    }

    public function dayOfWeek(): int
    {
        return match ($this) {
            self::Sun => 0,
            self::Mon => 1,
            self::Tue => 2,
            self::Wed => 3,
            self::Thu => 4,
            self::Fri => 5,
            self::Sat => 6,
        };
    }

    public function sqlDayOfWeek(): int
    {
        return $this->dayOfWeek() + 1;
    }
}
