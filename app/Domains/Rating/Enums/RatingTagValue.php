<?php

namespace App\Domains\Rating\Enums;

enum RatingTagValue: string
{
    case OnTime = 'on_time';
    case SafeDriving = 'safe_driving';
    case CleanCar = 'clean_car';
    case ReadyAtPickup = 'ready_at_pickup';
    case Friendly = 'friendly';
    case Quiet = 'quiet';

    /**
     * @return list<self>
     */
    public static function forSubject(RatingSubject $subject): array
    {
        return match ($subject) {
            RatingSubject::Driver => [self::OnTime, self::SafeDriving, self::CleanCar, self::Friendly, self::Quiet],
            RatingSubject::Passenger => [self::OnTime, self::ReadyAtPickup, self::Friendly, self::Quiet],
        };
    }

    public function appliesTo(RatingSubject $subject): bool
    {
        return in_array($this, self::forSubject($subject), true);
    }

    public function label(): string
    {
        return __("rating.tags.{$this->value}");
    }
}
