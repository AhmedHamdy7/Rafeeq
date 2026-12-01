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
        $all = UserVerification::query()
            ->where('user_id', $driver->id)
            ->whereIn('type', [VerificationType::DrivingLicence->value, VerificationType::GovernmentId->value])
            ->whereIn('status', [VerificationStatus::Approved->value, VerificationStatus::Pending->value])
            ->with('documents')
            ->get();
        $verifications = $all->where('status', VerificationStatus::Approved);
        $renewingLicence = $all->first(fn (UserVerification $verification): bool => $verification->type === VerificationType::DrivingLicence
            && $verification->status === VerificationStatus::Pending);
        $carRenewal = $vehicle?->registration_renewal_submitted_at === null ? null : $vehicle->documents
            ->filter(fn (VehicleDocument $document): bool => (bool) $document->is_renewal && in_array($document->type->value, VehicleDocument::REGISTRATION_TYPES, true))
            ->map(fn (VehicleDocument $document): ?string => $document->details['expiresAt'] ?? null)
            ->filter()
            ->max();

        $registration = $vehicle?->documents
            ->filter(fn (VehicleDocument $document): bool => in_array($document->type->value, VehicleDocument::REGISTRATION_TYPES, true) && $document->expires_at !== null)
            ->sortByDesc('expires_at')
            ->first();

        $licence = $verifications->firstWhere('type', VerificationType::DrivingLicence);
        $identity = $verifications->firstWhere('type', VerificationType::GovernmentId);

        return [
            self::paper('car_licence', $registration?->expires_at, $registration?->updated_at, $vehicle?->registration_renewal_submitted_at !== null, $carRenewal),
            self::paper(
                'driving_licence',
                $licence?->expires_at ?? $driver->driverProfile?->licence_expiry,
                $licence?->reviewed_at,
                $renewingLicence !== null,
                $renewingLicence?->documents->map(fn ($document): ?string => $document->details['expiresAt'] ?? null)->filter()->max(),
            ),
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
            // A renewal waiting for its check is already handled: no "ends soon" nag about it.
            if ($paper['endsAt'] === null || in_array($paper['state'], ['valid', 'checking'], true)) {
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
    /**
     * `endsAt` is always the APPROVED date: a renewal waiting for its check never extends it, and
     * never shortens it either, so it cannot stop him driving while the approved paper is valid.
     */
    private static function paper(string $key, ?CarbonInterface $endsAt, ?CarbonInterface $checkedAt, bool $renewing = false, ?string $renewalEndsAt = null): array
    {
        return [
            'key' => $key,
            'endsAt' => $endsAt?->toDateString(),
            'state' => match (true) {
                $renewing => 'checking',
                $endsAt === null => 'valid',
                $endsAt->isPast() => 'expired',
                $endsAt->lte(now()->addDays(PaperReminders::warningDays())) => 'ends_soon',
                default => 'valid',
            },
            'checkedAt' => $checkedAt?->toIso8601String(),
            'renewalEndsAt' => $renewing ? $renewalEndsAt : null,
        ];
    }
}
