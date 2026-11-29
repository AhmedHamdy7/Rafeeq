<?php

namespace App\Domains\Identity\Enums;

enum UserPlaceKind: string
{
    case Home = 'home';
    case Work = 'work';
    case Other = 'other';

    public function isSingle(): bool
    {
        return $this !== self::Other;
    }
}
