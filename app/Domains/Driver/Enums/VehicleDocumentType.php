<?php

namespace App\Domains\Driver\Enums;

enum VehicleDocumentType: string
{
    /*
     * One image of the registration — what every app sent before F2-4. Still accepted, and still
     * enough on its own, until every installed app sends the two sides below.
     */
    case Registration = 'registration';

    // F2-4 (PROF-14): the car licence has two sides, each its own upload.
    case RegistrationFront = 'registration_front';
    case RegistrationBack = 'registration_back';

    // Accepted, never required (F2-15, PROF-13).
    case Insurance = 'insurance';
    case Inspection = 'inspection';

    case CarPhotoFront = 'car_photo_front';
    case CarPhotoBack = 'car_photo_back';
    case CarPhotoInside = 'car_photo_inside';
    case CarPhotoPlate = 'car_photo_plate';

    /**
     * @return list<self>
     */
    public static function carPhotos(): array
    {
        return [self::CarPhotoFront, self::CarPhotoBack, self::CarPhotoInside, self::CarPhotoPlate];
    }

    public function paperKind(): ?string
    {
        return $this->isRegistration() ? 'car_licence' : null;
    }

    public function paperSide(): string
    {
        return $this === self::RegistrationBack ? 'back' : 'front';
    }

    public function photoSlot(): string
    {
        return substr($this->value, strlen('car_photo_'));
    }

    public function isCarPhoto(): bool
    {
        return in_array($this, self::carPhotos(), true);
    }

    /** Any of the registration images — the one car paper the five driver items need. */
    public function isRegistration(): bool
    {
        return in_array($this, [self::Registration, self::RegistrationFront, self::RegistrationBack], true);
    }
}
