<?php

namespace App\Domains\Booking\Enums;

enum DeclineReason: string
{
    case CarFull = 'car_full';
    case PickupOffRoad = 'pickup_off_road';
    case DifferentTime = 'different_time';
    case Other = 'other';
}
