<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleDocumentType;
use App\Domains\Driver\Enums\VehicleSuspensionReason;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Identity\Enums\SecurityEventType;
use App\Domains\Identity\Support\SecurityLog;
use App\Domains\Verification\Support\PaperRead;
use App\Domains\Verification\Support\PaperText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class AutoApproveCarRenewalAction
{
    public function __construct(private VehicleSuspensionAction $vehicles) {}

    public function attempt(string $vehicleId): bool
    {
        return DB::transaction(function () use ($vehicleId): bool {
            $vehicle = Vehicle::query()->whereKey($vehicleId)->lockForUpdate()->first();

            if ($vehicle === null || ! self::isWaiting($vehicle)) {
                return false;
            }

            $licence = $vehicle->documents()->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->get();
            $endsOn = self::clearEndDate($vehicle, $licence);

            if ($endsOn === null) {
                return false;
            }

            $this->vehicles->approveRenewal($vehicle, null, $endsOn);

            SecurityLog::record(SecurityEventType::DriverPaperAutoApproved, $vehicle->driverProfile->user, metadata: [
                'vehicle_id' => $vehicle->id,
                'expires_on' => $endsOn,
            ]);

            return true;
        });
    }

    private static function isWaiting(Vehicle $vehicle): bool
    {
        return $vehicle->registration_renewal_submitted_at !== null
            && $vehicle->driverProfile?->status === DriverProfileStatus::Approved
            && ($vehicle->verification_status === VehicleVerificationStatus::Approved
                || $vehicle->suspension_reason === VehicleSuspensionReason::RegistrationExpired->value);
    }

    /**
     * @param  Collection<int, VehicleDocument>  $licence
     */
    private static function clearEndDate(Vehicle $vehicle, Collection $licence): ?string
    {
        $renewed = $licence->filter(fn (VehicleDocument $document): bool => (bool) $document->is_renewal);
        $sides = $renewed->map(fn (VehicleDocument $document): string => $document->type->value)->all();
        $complete = in_array(VehicleDocumentType::Registration->value, $sides, true)
            || count(array_intersect($sides, [VehicleDocumentType::RegistrationFront->value, VehicleDocumentType::RegistrationBack->value])) === 2;

        if (! $complete || $renewed->contains(fn (VehicleDocument $document): bool => $document->read_at === null)) {
            return null;
        }

        $reads = $renewed->pluck('ocr_payload')->filter()->values();

        if ($reads->isEmpty() || (int) $reads->min('confidence') < PaperRead::autoApproveConfidence()) {
            return null;
        }

        $read = [];

        foreach ($reads as $one) {
            foreach (array_filter($one['fields'], fn (mixed $value): bool => $value !== null) as $field => $value) {
                if (isset($read[$field]) && ! self::same($read[$field], $value)) {
                    return null;
                }

                $read[$field] = $value;
            }
        }

        $endsOn = $read['expiresOn'] ?? null;
        $approvedUntil = $licence->max('expires_at')?->toDateString();

        $clear = $endsOn !== null
            && $approvedUntil !== null
            && $endsOn > now('Africa/Cairo')->toDateString()
            && $endsOn > $approvedUntil
            && isset($read['plate'])
            && self::same($read['plate'], $vehicle->plate_number)
            && $reads->contains(fn (array $one): bool => $one['nameMatches'])
            && collect(['make', 'model', 'colour'])->every(fn (string $field): bool => ! isset($read[$field]) || self::same($read[$field], $vehicle->{$field}))
            && (! isset($read['seats']) || (int) $read['seats'] >= (int) $vehicle->approved_seats)
            && $renewed->every(fn (VehicleDocument $document): bool => collect($document->declared_payload ?? [])
                ->every(fn (string|int $value, string $field): bool => isset($read[$field]) && self::same($read[$field], $value)));

        return $clear ? $endsOn : null;
    }

    private static function same(string|int $one, string|int|null $other): bool
    {
        return PaperText::key((string) $one) === PaperText::key((string) $other);
    }
}
