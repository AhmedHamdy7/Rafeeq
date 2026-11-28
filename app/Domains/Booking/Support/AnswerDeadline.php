<?php

namespace App\Domains\Booking\Support;

use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Carbon\CarbonImmutable;

final readonly class AnswerDeadline
{
    public const string TIMEZONE = 'Africa/Cairo';

    public function __construct(
        public int $hours,
        public int $eveningHour,
        public int $lateWindowMinutes,
        public int $cutoffMinutes,
    ) {}

    public static function fromSettings(): self
    {
        return new self(
            BookingRules::answerDeadlineHours(),
            BookingRules::answerDeadlineEveningHour(),
            BookingRules::lateRequestWindowMinutes(),
            BookingRules::lateRequestCutoffMinutes(),
        );
    }

    public function isTooLate(CarbonImmutable $sentAt, CarbonImmutable $pickupAt): bool
    {
        return $sentAt->addMinutes($this->cutoffMinutes)->gt($pickupAt);
    }

    public function forRequest(CarbonImmutable $sentAt, CarbonImmutable $pickupAt): CarbonImmutable
    {
        if ($this->isTooLate($sentAt, $pickupAt)) {
            throw DomainException::of(ErrorCode::RequestTooLate, fields: [
                'pickupAt' => $pickupAt->toIso8601String(),
            ]);
        }

        return $this->compute($sentAt, $pickupAt);
    }

    public function forAnswer(CarbonImmutable $from, CarbonImmutable $pickupAt): CarbonImmutable
    {
        return $this->isTooLate($from, $pickupAt) ? $pickupAt->utc() : $this->compute($from, $pickupAt);
    }

    public function evening(CarbonImmutable $pickupAt): CarbonImmutable
    {
        return $pickupAt->setTimezone(self::TIMEZONE)
            ->startOfDay()
            ->subDay()
            ->setTime($this->eveningHour, 0)
            ->utc();
    }

    private function compute(CarbonImmutable $sentAt, CarbonImmutable $pickupAt): CarbonImmutable
    {
        $sentAt = $sentAt->utc();
        $evening = $this->evening($pickupAt);

        if ($sentAt->lt($evening)) {
            return $sentAt->addHours($this->hours)->min($evening);
        }

        return $sentAt->addMinutes($this->lateWindowMinutes)->min($pickupAt->utc()->subMinutes($this->cutoffMinutes));
    }
}
