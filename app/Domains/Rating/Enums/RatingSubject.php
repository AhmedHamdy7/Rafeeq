<?php

namespace App\Domains\Rating\Enums;

enum RatingSubject: string
{
    case Driver = 'driver';
    case Passenger = 'passenger';

    public static function of(RatingDirection $direction): self
    {
        return $direction === RatingDirection::PassengerToDriver ? self::Driver : self::Passenger;
    }

    public function direction(): RatingDirection
    {
        return $this === self::Driver ? RatingDirection::PassengerToDriver : RatingDirection::DriverToPassenger;
    }
}
