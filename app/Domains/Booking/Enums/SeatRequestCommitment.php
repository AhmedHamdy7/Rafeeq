<?php

namespace App\Domains\Booking\Enums;

enum SeatRequestCommitment: string
{
    case OneRide = 'one_ride';
    case EveryWeek = 'every_week';
}
