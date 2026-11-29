<?php

namespace App\Domains\Verification\Enums;

enum RejectionCode: string
{
    case Blurry = 'blurry';
    case Glare = 'glare';
    case Expired = 'expired';
    case NameMismatch = 'name_mismatch';
    case NotALicence = 'not_a_licence';
    case Other = 'other';

    public function canRetake(): bool
    {
        return $this !== self::NameMismatch;
    }

    public function talkToUs(): bool
    {
        return $this === self::NameMismatch;
    }
}
