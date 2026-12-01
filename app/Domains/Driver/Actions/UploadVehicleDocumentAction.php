<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleDocumentType;
use App\Domains\Driver\Enums\VehicleRejectedItem;
use App\Domains\Driver\Enums\VehicleSuspensionReason;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Driver\Support\DuplicateDetector;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Support\DocumentIntake;
use App\Domains\Verification\Support\DocumentStorage;
use App\Domains\Verification\Support\VerificationSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Registration, insurance and inspection documents for a vehicle
 * (Chapter 3 §8).
 *
 * Goes through the same intake as identity documents — scanned, stripped of
 * metadata, then stored on the private disk. A vehicle registration carries the
 * owner's name and address, so it is no less sensitive than an ID.
 */
final readonly class UploadVehicleDocumentAction
{
    public function __construct(
        private DocumentIntake $intake,
        private DocumentStorage $storage,
        private ClearVehicleRejectionAction $clearRejection,
    ) {}

    /**
     * The profile is passed in rather than reached through `$vehicle->driverProfile`:
     * that relation would lazy-load, which `Model::preventLazyLoading()` turns
     * into an exception outside production — and the caller already has it.
     */
    public function execute(
        User $owner,
        DriverProfile $profile,
        Vehicle $vehicle,
        VehicleDocumentType $type,
        UploadedFile $file,
        array $details = [],
    ): VehicleDocument {
        $renewal = $this->isRenewal($profile, $vehicle, $type);

        if (! $renewal) {
            DriverApplicationState::assertVehicleEditable($profile->status, $vehicle);
        }

        $stored = $this->intake->accept($owner, $file, auditContext: [
            'vehicle_id' => $vehicle->id,
            'document_type' => $type->value,
        ]);

        $expiresAt = $details['expiresAt'] ?? null;
        $typed = $this->typedCarFields($vehicle, $type, $details, $renewal);
        $details = match (true) {
            $type->isRegistration() => $details,
            $type === VehicleDocumentType::CarPhotoPlate => array_intersect_key($details, ['plate' => true]),
            default => [],
        };

        return DB::transaction(function () use ($profile, $vehicle, $type, $stored, $expiresAt, $details, $renewal, $typed): VehicleDocument {
            if ($typed !== []) {
                $vehicle->forceFill($typed)->save();
            }

            $previousExpiry = $vehicle->documents()->where('type', $type->value)->value('expires_at');

            // One document per type: re-uploading a blurry registration
            // replaces it rather than leaving a reviewer two to choose from.
            $this->replaceExisting($vehicle, $type);

            $document = new VehicleDocument;

            $document->fill([
                'vehicle_id' => $vehicle->id,
                'type' => $type->value,
                'file_path' => $stored['path'],
                'file_hash' => $stored['hash'],
                'expires_at' => $renewal ? $previousExpiry : $expiresAt,
                // §18 retention: set at upload so a purge job never has to
                // infer it.
                'purge_after' => now()->addDays(VerificationSettings::documentRetentionDays())->toDateString(),
            ]);

            $document->forceFill(['details' => $details ?: null, 'is_renewal' => $renewal])->save();

            if ($renewal) {
                $vehicle->forceFill(['registration_renewal_submitted_at' => now(), 'rejection_reason' => null])->save();
            }

            if ($type->isRegistration()) {
                $this->clearRejection->execute($profile, $vehicle, VehicleRejectedItem::Registration);
            }

            if ($type->isCarPhoto()) {
                $this->clearRejection->execute($profile, $vehicle, VehicleRejectedItem::Details);
            }

            return $document;
        });
    }

    /**
     * The details he typed with the car licence (make, model, colour, seats, plate) or with the plate
     * photo (plate) complete his car while it is waiting for review; the reviewer can still correct
     * every one of them.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function typedCarFields(Vehicle $vehicle, VehicleDocumentType $type, array $details, bool $renewal): array
    {
        if ($renewal || $vehicle->verification_status === VehicleVerificationStatus::Approved) {
            return [];
        }

        $fields = match (true) {
            $type->isRegistration() => ['make' => 'make', 'model' => 'model', 'colour' => 'colour', 'seats' => 'seats', 'plate' => 'plate_number'],
            $type === VehicleDocumentType::CarPhotoPlate => ['plate' => 'plate_number'],
            default => [],
        };

        $typed = [];

        foreach ($fields as $input => $column) {
            if (isset($details[$input])) {
                $typed[$column] = $details[$input];
            }
        }

        if (isset($typed['seats']) && ($typed['seats'] < (int) config('rafeeq.driver.vehicle_minimum_seats') || $typed['seats'] > (int) config('rafeeq.driver.vehicle_maximum_seats'))) {
            unset($typed['seats']);
        }

        if (isset($typed['plate_number']) && DuplicateDetector::plateTaken((string) $typed['plate_number'], $vehicle->id)) {
            throw DomainException::of(ErrorCode::DriverDuplicateDetected);
        }

        return $typed;
    }

    private function isRenewal(DriverProfile $profile, Vehicle $vehicle, VehicleDocumentType $type): bool
    {
        return $type->isRegistration()
            && $profile->status === DriverProfileStatus::Approved
            && ($vehicle->verification_status === VehicleVerificationStatus::Approved
                || $vehicle->suspension_reason === VehicleSuspensionReason::RegistrationExpired->value);
    }

    private function replaceExisting(Vehicle $vehicle, VehicleDocumentType $type): void
    {
        $vehicle->documents()
            ->where('type', $type->value)
            ->get()
            ->each(function (VehicleDocument $stale): void {
                // Bytes first, then the row: the other order can leave a file
                // with no owner, which no purge job will ever find.
                $this->storage->disk()->delete($stale->file_path);
                $stale->delete();
            });
    }
}
