<?php

namespace App\Domains\Group\Enums;

enum GroupMemberRole: string
{
    case Driver = 'driver';
    case EveryWeek = 'every_week';
    case OneRide = 'one_ride';
}
