<?php

namespace App\Domains\Driver\Support;

use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Identity\Models\User;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\UserVerification;
use Carbon\CarbonInterface;

final class DriverPapers
{
    /**
     * @return list<array{key: string, endsAt: string|null, state: string, checkedAt: string|null}>
     */
    public static function for(User $driver, ?Vehicle $vehicle): array
    {
        $verifications = UserVerification::query()
            ->where('user_id', $driver->id)
            ->whereIn('type', [VerificationType::DrivingLicence->value, VerificationType::GovernmentId->value])
            ->where('status', VerificationStatus::Approved->value)
            ->get(['type', 'expires_at', 'reviewed_at']);

        $registration = $vehicle?->documents
            ->filter(fn (VehicleDocument $document): bool => in_array($document->type->value, VehicleDocument::REGISTRATION_TYPES, true) && $document->expires_at !== null)
            ->sortByDesc('expires_at')
            ->first();

        $licence = $verifications->firstWhere('type', VerificationType::DrivingLicence);
        $identity = $verifications->firstWhere('type', VerificationType::GovernmentId);

        return [
            self::paper('car_licence', $registration?->expires_at, $registration?->updated_at),
            self::paper('driving_licence', $licence?->expires_at ?? $driver->driverProfile?->licence_expiry, $licence?->reviewed_at),
            self::paper('national_id', $identity?->expires_at, $identity?->reviewed_at),
        ];
    }

    /**
     * @param  list<array{key: string, endsAt: string|null, state: string, checkedAt: string|null}>  $papers
     * @return array{key: string, endsAt: string, daysLeft: int}|null
     */
    public static function endingSoon(array $papers): ?array
    {
        $soonest = null;

        foreach ($papers as $paper) {
            if ($paper['endsAt'] === null || $paper['state'] === 'valid') {
                continue;
            }

            if ($soonest === null || $paper['endsAt'] < $soonest['endsAt']) {
                $soonest = $paper;
            }
        }

        return $soonest === null ? null : [
            'key' => $soonest['key'],
            'endsAt' => $soonest['endsAt'],
            'daysLeft' => PaperReminders::daysLeft(now()->parse($soonest['endsAt'])),
        ];
    }

    /**
     * @return array{key: string, endsAt: string|null, state: string, checkedAt: string|null}
     */
    private static function paper(string $key, ?CarbonInterface $endsAt, ?CarbonInterface $checkedAt): array
    {
        return [
            'key' => $key,
            'endsAt' => $endsAt?->toDateString(),
            'state' => match (true) {
                $endsAt === null => 'valid',
                $endsAt->isPast() => 'expired',
                $endsAt->lte(now()->addDays(PaperReminders::warningDays())) => 'ends_soon',
                default => 'valid',
            },
            'checkedAt' => $checkedAt?->toIso8601String(),
        ];
    }
}
