<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Support\CarLicencePapers;
use App\Domains\Driver\Support\DuplicateDetector;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Support\PaperDetails;

final readonly class ApproveCarLicenceAction
{
    /**
     * @param  array<string, mixed>  $corrections
     */
    public function execute(Vehicle $vehicle, array $corrections = []): void
    {
        $corrections = PaperDetails::from($corrections);
        $papers = CarLicencePapers::current($vehicle);
        $plate = $corrections['plate'] ?? CarLicencePapers::value($vehicle, 'plate');
        $changes = array_intersect_key($corrections, array_flip(['make', 'model', 'colour']));

        if ($plate !== null) {
            if (DuplicateDetector::plateTaken((string) $plate, $vehicle->id)) {
                throw DomainException::of(ErrorCode::DriverDuplicateDetected);
            }

            $changes['plate_number'] = (string) $plate;
        }

        $vehicle->forceFill($changes)->save();

        $today = now('Africa/Cairo')->toDateString();

        foreach ($papers as $paper) {
            if ($corrections !== []) {
                $paper->details = [...($paper->details ?? []), ...$corrections];
            }

            $endsOn = $paper->details['expiresAt'] ?? null;

            if (isset($corrections['expiresAt']) || ($paper->expires_at === null && $endsOn !== null && $endsOn > $today)) {
                $paper->expires_at = $endsOn;
            }

            $paper->save();
        }
    }
}
