<?php

namespace App\Domains\Booking\Enums;

enum SeatOfferScope: string
{
    case OneDate = 'one_date';
    case EveryWeekday = 'every_weekday';
}
