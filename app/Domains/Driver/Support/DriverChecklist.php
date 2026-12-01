<?php

namespace App\Domains\Driver\Support;

use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleDocumentType;
use App\Domains\Driver\Enums\VehicleRejectedItem;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Identity\Enums\AccountStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Verification\Enums\RejectionCode;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\IdentityDocument;
use App\Domains\Verification\Models\UserVerification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The driver's five-item checklist, as the design draws it (Feature 02 v3: "Driver has **five
 * checklist items in any order**: (1) ID front/back, (2) selfie, (3) licence, (4) vehicle
 * registration, (5) vehicle details; **manual admin approval** after all required items").
 *
 * 🔴 A READ MODEL over three tables that already hold all of it, not a new table.
 *
 *   - items 1–3 are `user_verifications` rows (`government_id`, `selfie`, `driving_licence`)
 *   - item 4 is a `vehicle_documents` row of type `registration`
 *   - item 5 is the `vehicles` row itself — make, model, plate, seats
 *
 * `VerificationCentre` is the equivalent for the IDENTITY levels and is deliberately left alone:
 * it answers "what has been checked about this person" across four levels including `phone` and
 * `organization`, which have nothing to do with being allowed to drive. The design shows the two
 * as separate cards — `Level X of 4` in the verification centre, `Level X of 5` on the driver card
 * — so merging them would have produced a count that matched neither screen.
 *
 * What this does NOT do is decide anything. Publishing and starting are gated by
 * `CreateCommuteOfferAction` and `usableVehicle()`, which read the underlying rows directly. This
 * is the screen's view of the same facts, so a bug here shows the wrong progress bar; it cannot let
 * anybody drive.
 */
final class DriverChecklist
{
    public const int EXPECTED_HOURS = 24;

    /**
     * @return array{
     *     overall: string,
     *     completed: int,
     *     of: int,
     *     items: array<int, array<string, mixed>>,
     *     licenceExpiresAt: string|null,
     *     actionItem: array{key: string, status: string, rejectionReason: string|null, side: string|null}|null,
     *     suspensionReason: string|null,
     *     groups: list<array{key: string, state: string, detail: string|null, parts: list<array{key: string, state: string}>, editableUntil: string|null, editable: bool, rejection: array{reason: string|null, reasonCode: string, side: string|null, canRetake: bool, talkToUs: bool}|null}>,
     *     expectedHours: int,
     *     seatsOnLicence: int|null,
     *     seatsOffered: int|null,
     * }
     */
    public static function for(User $user, bool $withSeats = true): array
    {
        $user->loadMissing(['verifications.documents', 'driverProfile.vehicles.documents']);

        $verifications = $user->verifications->keyBy(
            fn (UserVerification $verification) => $verification->type->value
        );

        $profile = $user->driverProfile;
        $vehicle = $profile?->vehicles->firstWhere('verification_status', VehicleVerificationStatus::Rejected)
            ?? $profile?->vehicles->firstWhere('is_active', true)
            ?? $profile?->vehicles->first();

        $items = [
            self::fromVerification('government_id', $verifications->get(VerificationType::GovernmentId->value)),
            self::fromVerification('selfie', $verifications->get(VerificationType::Selfie->value)),
            self::licenceItem($verifications->get(VerificationType::DrivingLicence->value), self::licenceExpiry($verifications, $profile), $profile),
            self::vehicleRegistration($vehicle, $profile),
            self::vehicleDetails($vehicle, $profile),
        ];

        $photos = self::carPhotos($vehicle, $profile);

        $accountSuspended = $user->account_status === AccountStatus::Suspended;
        $overall = $accountSuspended ? 'suspended' : self::overall($profile, $items, $verifications);

        if ($accountSuspended || $profile?->status === DriverProfileStatus::Suspended) {
            $photos = array_map(fn (array $photo): array => [...$photo, 'status' => 'suspended', 'rejection' => null], $photos);

            foreach ($items as $index => $item) {
                $items[$index]['status'] = 'suspended';
                $items[$index]['rejectionReason'] = null;
                $items[$index]['rejection'] = null;
            }
        }

        $groups = self::groups($items, $photos, $profile, self::licenceEndKnown($verifications, $profile), $vehicle);

        return [
            'overall' => $overall,
            'completed' => count(array_filter($groups, fn (array $group): bool => $group['state'] === 'approved')),
            'of' => count($groups),
            'items' => $items,
            'licenceExpiresAt' => self::licenceExpiry($verifications, $profile)?->toIso8601String(),
            'actionItem' => self::actionItem($items, $profile),
            'suspensionReason' => $profile?->status === DriverProfileStatus::Suspended ? $profile->rejection_reason : null,
            'groups' => $groups,
            'expectedHours' => self::EXPECTED_HOURS,
            'seatsOnLicence' => $withSeats ? CarLicencePapers::seats($vehicle) : null,
            'seatsOffered' => $withSeats && $profile !== null ? SeatsOffered::by((string) $user->id) : null,
        ];
    }

    /**
     * @return list<array{key: string, status: string, rejection: array{reason: string|null, reasonCode: string, side: string|null, canRetake: bool, talkToUs: bool}|null}>
     */
    private static function carPhotos(?Vehicle $vehicle, ?DriverProfile $profile): array
    {
        $uploaded = $vehicle?->documents->map(fn (VehicleDocument $document): string => $document->type->value)->all() ?? [];
        $rejection = self::vehicleDetails($vehicle, $profile)['rejection'];

        return array_map(fn (VehicleDocumentType $slot): array => [
            'key' => $slot->photoSlot(),
            'status' => $vehicle !== null && in_array($slot->value, $uploaded, true)
                ? self::carStatus($vehicle, $profile, VehicleRejectedItem::Details)
                : 'not_started',
            'rejection' => $rejection,
        ], VehicleDocumentType::carPhotos());
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  list<array{key: string, status: string, rejection: array{reason: string|null, reasonCode: string, side: string|null, canRetake: bool, talkToUs: bool}|null}>  $photos
     * @return list<array{key: string, state: string, detail: string|null, parts: list<array{key: string, state: string}>, editableUntil: string|null, editable: bool, rejection: array{reason: string|null, reasonCode: string, side: string|null, canRetake: bool, talkToUs: bool}|null}>
     */
    private static function groups(array $items, array $photos, ?DriverProfile $profile, ?CarbonInterface $licenceEnds, ?Vehicle $vehicle): array
    {
        $car = self::carDetail($vehicle);
        $details = [
            'id_selfie' => null,
            'driving_licence' => $licenceEnds === null ? null : (string) __('driver.checklist.until', ['date' => CarbonImmutable::instance($licenceEnds)->locale(app()->getLocale())->translatedFormat('M Y')]),
            'car_licence' => $car,
            'car_photos' => $car,
        ];
        $byKey = array_column($items, null, 'key');
        $editable = $profile === null || in_array($profile->status, [DriverProfileStatus::Draft, DriverProfileStatus::Rejected], true);
        $groups = [];

        foreach ([
            'id_selfie' => [$byKey['government_id'], $byKey['selfie']],
            'driving_licence' => [$byKey['driving_licence']],
            'car_licence' => [$byKey['vehicle_registration']],
            'car_photos' => $photos,
        ] as $key => $members) {
            $parts = [];
            $rejection = null;

            foreach ($members as $member) {
                $parts[] = ['key' => (string) $member['key'], 'state' => self::state((string) $member['status'])];
                $rejection ??= $member['rejection'] ?? null;
            }

            $groups[] = [
                'key' => $key,
                'state' => $rejection !== null ? 'action_needed' : self::worst(array_column($parts, 'state')),
                'detail' => $details[$key],
                'parts' => $parts,
                'editableUntil' => null,
                'editable' => $editable,
                'rejection' => $rejection,
            ];
        }

        return $groups;
    }

    /**
     * The car as he would recognise it on the checklist: its plate, else make and model.
     */
    private static function carDetail(?Vehicle $vehicle): ?string
    {
        if ($vehicle === null) {
            return null;
        }

        if (filled($vehicle->plate_number)) {
            return (string) $vehicle->plate_number;
        }

        $name = trim(((string) $vehicle->make).' '.((string) $vehicle->model));

        return $name === '' ? null : $name;
    }

    private static function state(string $status): string
    {
        return match ($status) {
            'not_started' => 'missing',
            'in_progress' => 'added',
            'under_review' => 'checking',
            'approved' => 'approved',
            'expired' => 'expired',
            default => 'action_needed',
        };
    }

    /**
     * @param  list<string>  $states
     */
    private static function worst(array $states): string
    {
        foreach (['action_needed', 'expired', 'missing', 'added', 'checking'] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return 'approved';
    }

    /**
     * @return array{reason: string|null, reasonCode: string, side: string|null, canRetake: bool, talkToUs: bool}|null
     */
    private static function rejection(bool $rejected, ?string $reason, ?RejectionCode $code, ?string $side): ?array
    {
        if (! $rejected) {
            return null;
        }

        $code ??= RejectionCode::Other;

        return [
            'reason' => $reason,
            'reasonCode' => $code->value,
            'side' => $side,
            'canRetake' => $code->canRetake(),
            'talkToUs' => $code->talkToUs(),
        ];
    }

    /**
     * @return array{
     *     overall: string,
     *     completed: int,
     *     of: int,
     *     licenceExpiresAt: string|null,
     *     actionItem: array{key: string, status: string, rejectionReason: string|null, side: string|null}|null,
     *     suspensionReason: string|null,
     * }
     */
    public const int CACHE_SECONDS = 60;

    /**
     * @return array{overall: string, completed: int, of: int, licenceExpiresAt: string|null, actionItem: array{key: string, status: string, rejectionReason: string|null, side: string|null}|null, suspensionReason: string|null, groups: list<array{key: string, state: string}>}
     */
    public static function cachedSummary(User $user, ?DriverProfile $profile = null): array
    {
        return Cache::remember(self::cacheKey((string) $user->id), self::CACHE_SECONDS, function () use ($user, $profile): array {
            if ($profile !== null && ! $user->relationLoaded('driverProfile')) {
                $user->setRelation('driverProfile', $profile);
            }

            return self::summary($user);
        });
    }

    public static function forget(?string $userId): void
    {
        if ($userId !== null) {
            Cache::forget(self::cacheKey($userId));
        }
    }

    public static function register(): void
    {
        UserVerification::saved(fn (UserVerification $verification) => self::forget((string) $verification->user_id));
        UserVerification::deleted(fn (UserVerification $verification) => self::forget((string) $verification->user_id));
        IdentityDocument::saved(fn (IdentityDocument $document) => self::forget(UserVerification::query()->whereKey($document->user_verification_id)->value('user_id')));
        DriverProfile::saved(fn (DriverProfile $profile) => self::forget((string) $profile->user_id));
        Vehicle::saved(fn (Vehicle $vehicle) => self::forget((string) $vehicle->driver_profile_id));
        Vehicle::deleted(fn (Vehicle $vehicle) => self::forget((string) $vehicle->driver_profile_id));
        VehicleDocument::saved(fn (VehicleDocument $document) => self::forget(Vehicle::query()->whereKey($document->vehicle_id)->value('driver_profile_id')));
    }

    private static function cacheKey(string $userId): string
    {
        return "driver-checklist:{$userId}";
    }

    public static function summary(User $user): array
    {
        $checklist = self::for($user, withSeats: false);

        return [
            'overall' => $checklist['overall'],
            'completed' => $checklist['completed'],
            'of' => $checklist['of'],
            'licenceExpiresAt' => $checklist['licenceExpiresAt'],
            'actionItem' => $checklist['actionItem'],
            'suspensionReason' => $checklist['suspensionReason'],
            'groups' => array_map(fn (array $group): array => ['key' => $group['key'], 'state' => $group['state'], 'detail' => $group['detail']], $checklist['groups']),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{key: string, status: string, rejectionReason: string|null, side: string|null}|null
     */
    private static function actionItem(array $items, ?DriverProfile $profile): ?array
    {
        if ($profile?->status === DriverProfileStatus::Suspended) {
            return null;
        }

        $item = collect($items)->firstWhere('status', 'action_needed')
            ?? collect($items)->firstWhere('status', 'expired');

        if ($item !== null) {
            return [
                'key' => (string) $item['key'],
                'status' => (string) $item['status'],
                'rejectionReason' => $item['rejectionReason'],
                'side' => $item['rejection']['side'] ?? null,
            ];
        }

        if ($profile?->status === DriverProfileStatus::Rejected) {
            return [
                'key' => 'application',
                'status' => 'action_needed',
                'rejectionReason' => $profile->rejection_reason,
                'side' => null,
            ];
        }

        return null;
    }

    /**
     * One of the three document levels.
     *
     * 🔴 `rejectionReason` travels with the item, because the design's `action` state names the
     * single document at fault — "Your driving licence was rejected: blurry photo. **Replace only
     * that document**" — and a per-item reason is the only way a screen can say that. A single
     * overall message would make somebody re-upload all five.
     *
     * @return array<string, mixed>
     */
    private static function fromVerification(string $key, ?UserVerification $verification, ?CarbonInterface $expiry = null): array
    {
        $expiry ??= $verification?->expires_at;
        $expired = $expiry !== null && $expiry->isPast();

        $status = match (true) {
            $verification === null => 'not_started',
            $expired => 'expired',
            $verification->status === VerificationStatus::Approved => 'approved',
            // `Pending` is this enum's word for "submitted, with a reviewer". There is no
            // `UnderReview` case — the design's "In review" chip maps onto this.
            $verification->status === VerificationStatus::Pending => 'under_review',
            $verification->status === VerificationStatus::ActionNeeded => 'action_needed',
            default => 'in_progress',
        };

        return [
            'key' => $key,
            'status' => $status,
            'rejectionReason' => $verification?->rejection_reason,
            'expiresAt' => $expiry?->toIso8601String(),
            'rejection' => self::rejection($status === 'action_needed', $verification?->rejection_reason, $verification?->rejection_code, $verification?->rejection_side),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function licenceItem(?UserVerification $licence, ?CarbonInterface $expiry, ?DriverProfile $profile): array
    {
        $item = self::fromVerification('driving_licence', $licence, $expiry);

        if ($item['status'] === 'under_review' && in_array($profile?->status, [DriverProfileStatus::Draft, DriverProfileStatus::Rejected], true)) {
            $item['status'] = 'in_progress';
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private static function vehicleRegistration(?Vehicle $vehicle, ?DriverProfile $profile): array
    {
        // F2-4: the single legacy image, or the two sides. One side alone is a start, not a finish.
        $papers = $vehicle?->documents->filter(fn ($doc) => $doc->type->isRegistration()) ?? collect();
        $types = $papers->map(fn ($doc) => $doc->type)->all();
        $complete = in_array(VehicleDocumentType::Registration, $types, true)
            || (in_array(VehicleDocumentType::RegistrationFront, $types, true) && in_array(VehicleDocumentType::RegistrationBack, $types, true));

        $document = $papers->sortBy(fn ($doc) => $doc->expires_at)->first();

        $expired = $document?->expires_at !== null && $document->expires_at->isPast();

        return [
            'key' => 'vehicle_registration',
            'status' => match (true) {
                $vehicle === null => 'not_started',
                self::isRejected($vehicle, VehicleRejectedItem::Registration) => 'action_needed',
                $document === null => 'not_started',
                ! $complete => 'in_progress',
                $vehicle->registration_renewal_submitted_at !== null => 'under_review',
                $expired => 'expired',
                // A vehicle document is approved with the vehicle it belongs to: the reviewer
                // decides on the car, not on each page of its paperwork separately.
                default => self::carStatus($vehicle, $profile, VehicleRejectedItem::Registration),
            },
            'rejectionReason' => self::carRejection($vehicle, VehicleRejectedItem::Registration),
            'expiresAt' => $document?->expires_at?->toIso8601String(),
            'rejection' => self::rejection($vehicle !== null && self::isRejected($vehicle, VehicleRejectedItem::Registration), $vehicle?->rejection_reason, $vehicle?->rejection_code, $vehicle?->rejection_side),
        ];
    }

    /**
     * Item 5 is the car's own details. "Not started" means she has not added a vehicle at all;
     * everything else follows the vehicle's own verification.
     *
     * @return array<string, mixed>
     */
    private static function vehicleDetails(?Vehicle $vehicle, ?DriverProfile $profile): array
    {
        return [
            'key' => 'vehicle_details',
            'status' => match (true) {
                $vehicle === null => 'not_started',
                default => self::carStatus($vehicle, $profile, VehicleRejectedItem::Details),
            },
            'rejectionReason' => self::carRejection($vehicle, VehicleRejectedItem::Details),
            'expiresAt' => null,
            'rejection' => self::rejection($vehicle !== null && self::isRejected($vehicle, VehicleRejectedItem::Details), $vehicle?->rejection_reason, $vehicle?->rejection_code, $vehicle?->rejection_side),
        ];
    }

    private static function carStatus(Vehicle $vehicle, ?DriverProfile $profile, VehicleRejectedItem $item): string
    {
        return match (true) {
            $vehicle->verification_status === VehicleVerificationStatus::Approved => 'approved',
            self::isRejected($vehicle, $item) => 'action_needed',
            $vehicle->verification_status === VehicleVerificationStatus::Suspended => 'suspended',
            in_array($profile?->status, [DriverProfileStatus::PendingReview, DriverProfileStatus::Approved], true) => 'under_review',
            default => 'in_progress',
        };
    }

    private static function carRejection(?Vehicle $vehicle, VehicleRejectedItem $item): ?string
    {
        return $vehicle !== null && self::isRejected($vehicle, $item) ? $vehicle->rejection_reason : null;
    }

    private static function isRejected(Vehicle $vehicle, VehicleRejectedItem $item): bool
    {
        return $vehicle->verification_status === VehicleVerificationStatus::Rejected
            && ($vehicle->rejected_item === null || $vehicle->rejected_item === $item);
    }

    /**
     * The one word the card's headline is chosen from.
     *
     * The design has six of these, and the order below is their precedence — which matters, because
     * several are true at once for a real driver. A suspended driver whose licence also expired
     * must read "suspended": it is the one a human being decided, and the one that tells her why
     * her commutes stopped.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  Collection<string, UserVerification>  $verifications
     */
    private static function overall(?DriverProfile $profile, array $items, $verifications): string
    {
        $status = $profile?->status;

        if ($status === DriverProfileStatus::Suspended) {
            return 'suspended';
        }

        $statuses = array_column($items, 'status');

        if (in_array('expired', $statuses, true) || $status === DriverProfileStatus::ExpiredDocuments) {
            return 'renewal_required';
        }

        if (in_array('action_needed', $statuses, true) || $status === DriverProfileStatus::Rejected) {
            return 'action_required';
        }

        if ($status === DriverProfileStatus::Approved) {
            return self::licenceExpiringSoon($verifications, $profile) ? 'expiring' : 'verified';
        }

        if ($status === DriverProfileStatus::PendingReview) {
            return 'under_review';
        }

        return array_intersect(['approved', 'in_progress', 'under_review'], $statuses) !== []
            ? 'in_progress'
            : 'not_started';
    }

    /**
     * @param  Collection<string, UserVerification>  $verifications
     */
    private static function licenceExpiringSoon($verifications, ?DriverProfile $profile): bool
    {
        $expiry = self::licenceExpiry($verifications, $profile);

        if ($expiry === null) {
            return false;
        }

        $days = PaperReminders::warningDays();

        return $expiry->isBetween(now(), now()->addDays($days));
    }

    /**
     * The licence end date as far as anybody knows it, for the checklist line: the reviewed date,
     * then what he typed, then the date sent with the licence photo.
     *
     * @param  Collection<string, UserVerification>  $verifications
     */
    private static function licenceEndKnown($verifications, ?DriverProfile $profile): ?CarbonInterface
    {
        $licence = $verifications->get(VerificationType::DrivingLicence->value);

        return $licence?->expires_at
            ?? $profile?->licence_expiry
            ?? self::typedLicenceEnd($licence);
    }

    private static function typedLicenceEnd(?UserVerification $licence): ?CarbonInterface
    {
        $today = now('Africa/Cairo')->toDateString();
        $date = $licence?->documents
            ->whereNull('purged_at')
            ->map(fn ($document): ?string => $document->details['expiresAt'] ?? null)
            ->filter(fn (?string $date): bool => $date !== null && $date > $today)
            ->min();

        return $date === null ? null : CarbonImmutable::parse($date);
    }

    /**
     * @param  Collection<string, UserVerification>  $verifications
     */
    private static function licenceExpiry($verifications, ?DriverProfile $profile): ?CarbonInterface
    {
        $licence = $verifications->get(VerificationType::DrivingLicence->value);

        return $licence?->expires_at
            ?? ($licence?->status === VerificationStatus::Approved ? $profile?->licence_expiry : null);
    }
}
