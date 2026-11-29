<?php

namespace App\Domains\Group\Enums;

enum GroupLeaveReason: string
{
    case TimesChanged = 'times_changed';
    case Moved = 'moved';
    case FoundAnother = 'found_another';
    case TheRide = 'the_ride';
    case Other = 'other';
}
