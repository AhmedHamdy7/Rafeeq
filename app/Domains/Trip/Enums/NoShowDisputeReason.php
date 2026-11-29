<?php

namespace App\Domains\Trip\Enums;

enum NoShowDisputeReason: string
{
    case IWasAtPickup = 'i_was_at_pickup';
    case DriverNotAtPoint = 'driver_not_at_point';
    case SomethingElse = 'something_else';
}
