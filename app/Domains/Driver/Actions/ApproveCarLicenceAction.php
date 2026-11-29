<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Support\CarLicencePapers;
use App\Domains\Driver\Support\DuplicateDetector;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Support\PaperText;

final readonly class ApproveCarLicenceAction
{
    public function execute(Vehicle $vehicle, ?string $chosenPlate = null): void
    {
        $chosen = trim(PaperText::clean((string) $chosenPlate));
        $plate = $chosen !== '' ? $chosen : CarLicencePapers::plate($vehicle);

        if ($plate !== null) {
            if (DuplicateDetector::plateTaken($plate, $vehicle->id)) {
                throw DomainException::of(ErrorCode::DriverDuplicateDetected);
            }

            $vehicle->forceFill(['plate_number' => $plate])->save();
        }

        $today = now('Africa/Cairo')->toDateString();

        foreach (CarLicencePapers::current($vehicle) as $document) {
            $endsOn = $document->declared_payload['expiresOn'] ?? $document->ocr_payload['fields']['expiresOn'] ?? null;

            if ($document->expires_at === null && $endsOn !== null && $endsOn > $today) {
                $document->forceFill(['expires_at' => $endsOn])->save();
            }
        }
    }
}
