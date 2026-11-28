<?php

namespace App\Domains\Booking\Enums;

enum CommuteSwapStatus: string
{
    case Scheduled = 'scheduled';
    case Applied = 'applied';
    case Undone = 'undone';
}
