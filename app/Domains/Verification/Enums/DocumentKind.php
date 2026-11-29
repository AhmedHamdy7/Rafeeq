<?php

namespace App\Domains\Verification\Enums;

enum DocumentKind: string
{
    case NationalIdFront = 'national_id_front';
    case NationalIdBack = 'national_id_back';
    case Selfie = 'selfie';
    case LicenceFront = 'licence_front';
    case LicenceBack = 'licence_back';
    case Badge = 'badge';

    public function paperKind(): ?string
    {
        return match ($this) {
            self::NationalIdFront, self::NationalIdBack => 'national_id',
            self::LicenceFront, self::LicenceBack => 'driving_licence',
            self::Selfie, self::Badge => null,
        };
    }

    public function paperSide(): string
    {
        return $this === self::NationalIdBack || $this === self::LicenceBack ? 'back' : 'front';
    }
}
