<?php

namespace App\Domains\Driver\Support;

use App\Domains\Driver\Enums\VehicleDocumentType;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use Illuminate\Support\Collection;

final class CarLicencePapers
{
    /**
     * @return Collection<int, VehicleDocument>
     */
    public static function current(Vehicle $vehicle): Collection
    {
        $documents = $vehicle->relationLoaded('documents') ? $vehicle->documents : $vehicle->documents()->get();

        $licence = $documents
            ->filter(fn (VehicleDocument $document): bool => $document->type->isRegistration())
            ->sortBy(fn (VehicleDocument $document): int => $document->type === VehicleDocumentType::RegistrationBack ? 1 : 0)
            ->values();

        $renewed = $licence->filter(fn (VehicleDocument $document): bool => (bool) $document->is_renewal)->values();

        return $renewed->isEmpty() ? $licence : $renewed;
    }

    public static function value(Vehicle $vehicle, string $field): string|int|null
    {
        $documents = self::current($vehicle);

        foreach ($documents as $document) {
            if (isset($document->declared_payload[$field])) {
                return $document->declared_payload[$field];
            }
        }

        foreach ($documents as $document) {
            if (isset($document->ocr_payload['fields'][$field])) {
                return $document->ocr_payload['fields'][$field];
            }
        }

        return null;
    }

    public static function seats(?Vehicle $vehicle): ?int
    {
        $seats = $vehicle === null ? null : self::value($vehicle, 'seats');

        return $seats === null ? null : (int) $seats;
    }

    public static function plate(Vehicle $vehicle): ?string
    {
        $plate = self::value($vehicle, 'plate');

        return $plate === null || mb_strlen((string) $plate) > 20 ? null : (string) $plate;
    }
}
