<?php

namespace App\Domains\Card\Enums;

enum CardTag: string
{
    case Waiting = 'WAITING';
    case NeedsYou = 'NEEDS_YOU';
    case Booked = 'BOOKED';
    case Live = 'LIVE';
    case Done = 'DONE';
}
