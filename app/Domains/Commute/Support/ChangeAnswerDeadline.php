<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Support\BookingRules;
use Carbon\CarbonImmutable;

final readonly class ChangeAnswerDeadline
{
    public const string TIMEZONE = 'Africa/Cairo';

    public function __construct(public int $eveningHour) {}

    public static function fromSettings(): self
    {
        return new self(BookingRules::answerDeadlineEveningHour());
    }

    public function for(?string $lastRideDate, string $effectiveFrom, CarbonImmutable $now): ?CarbonImmutable
    {
        $eve = $this->eveningOf(CarbonImmutable::parse($effectiveFrom, self::TIMEZONE)->subDay()->toDateString());

        if ($lastRideDate !== null) {
            $own = $this->eveningOf($lastRideDate);

            if ($own->gt($now) && $own->lte($eve)) {
                return $own;
            }
        }

        return $eve->gt($now) ? $eve : null;
    }

    public function effectiveAt(string $effectiveFrom): CarbonImmutable
    {
        return CarbonImmutable::parse($effectiveFrom, self::TIMEZONE)->startOfDay()->utc();
    }

    private function eveningOf(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, self::TIMEZONE)->startOfDay()->setTime($this->eveningHour, 0)->utc();
    }
}
