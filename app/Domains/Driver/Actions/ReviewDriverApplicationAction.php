<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Commute\Actions\ChangeCommuteStatusAction;
use App\Domains\Commute\Enums\CommuteOperationReason;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleRejectedItem;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Enums\VerificationLogAction;
use App\Domains\Driver\Events\DriverVerified;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VerificationLog;
use App\Domains\Identity\Enums\SecurityEventType;
use App\Domains\Identity\Support\SecurityLog;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Actions\ReviewVerificationAction;
use App\Domains\Verification\Enums\RejectionCode;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\UserVerification;
use App\Domains\Verification\Support\VerificationCentre;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A reviewer's decision on a driver application (Chapter 3 §10, §11).
 *
 * Every decision writes a `verification_logs` row inside the same transaction
 * as the change it records. That table is append-only and keeps the old and new
 * value, so the audit trail cannot drift from what happened — and cannot be
 * edited afterwards by whoever made the decision.
 *
 * The HTTP/Livewire surface belongs to the admin dashboard (Phase 13); this is
 * the rule about what a decision means, which Phase 4 owns.
 */
final readonly class ReviewDriverApplicationAction
{
    public function __construct(
        private ChangeCommuteStatusAction $commutes,
        private ReviewVerificationAction $reviewVerification,
        private ApproveCarLicenceAction $carLicence,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $corrections
     */
    public function approve(DriverProfile $profile, AdminUser $reviewer, array $corrections = [], ?CarbonImmutable $licenceEndsOn = null): DriverProfile
    {
        $this->assertDecidable($profile);

        // §16 story 2: an expired licence blocks approval, not just
        // submission. Time passes while an application sits in the queue.
        $licenceEnds = $licenceEndsOn ?? $profile->licence_expiry;

        if ($licenceEnds === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'licenceEndsOn' => [__('validation.required', ['attribute' => 'licence end date'])],
            ]);
        }

        if (! $licenceEnds->isFuture()) {
            throw DomainException::of(ErrorCode::LicenceExpired);
        }

        /*
         * 🔴 F2-2 (B33): all five items, the selfie included. Submit only needs the ID and the selfie
         * SENT (F2-1: everything goes in any order), so this is the one place that makes sure a
         * reviewer actually approved them. The selfie was the gap: nothing ever required it, so a
         * driver could be approved with no face on record to match against the ID.
         */
        $unapproved = VerificationCentre::missingFrom($profile->user, [VerificationType::GovernmentId, VerificationType::Selfie]);

        if ($unapproved !== []) {
            throw DomainException::of(ErrorCode::DriverApplicationIncomplete, fields: [
                'missing' => $unapproved,
            ]);
        }

        $licence = UserVerification::query()
            ->where('user_id', $profile->user_id)
            ->where('type', VerificationType::DrivingLicence->value)
            ->first();

        if ($licence?->status === VerificationStatus::ActionNeeded) {
            throw DomainException::of(ErrorCode::DriverApplicationIncomplete, fields: [
                'missing' => [VerificationType::DrivingLicence->value],
            ]);
        }

        return DB::transaction(function () use ($profile, $reviewer, $licence, $corrections, $licenceEndsOn): DriverProfile {
            $previous = $profile->status;

            if ($licence !== null && $licence->status !== VerificationStatus::Approved) {
                $licence->forceFill(['status' => VerificationStatus::Pending->value])->save();
                $this->reviewVerification->approve($licence, $reviewer, $licenceEndsOn, notify: false);
            }

            if ($licenceEndsOn !== null) {
                $profile->licence_expiry = $licenceEndsOn;
            }

            $profile->status = DriverProfileStatus::Approved->value;
            $profile->reviewer_id = $reviewer->id;
            $profile->verified_at = now();
            $profile->rejection_reason = null;
            $profile->save();

            // Approving the driver approves the car they were reviewed with.
            // Leaving it pending would produce an approved driver who still
            // cannot publish anything, with nothing on screen explaining why.
            $profile->vehicles()->get()->each(function (Vehicle $vehicle) use ($corrections): void {
                $this->carLicence->execute($vehicle, $corrections[$vehicle->id] ?? []);

                $vehicle->forceFill([
                    'verification_status' => VehicleVerificationStatus::Approved->value,
                ])->save();
            });

            $this->log($profile, $reviewer, VerificationLogAction::Approve, $previous, null);

            SecurityLog::record(SecurityEventType::DriverApproved, $profile->user, metadata: [
                'reviewer_id' => $reviewer->id,
            ]);

            /*
             * Feature 03 files §8 "documents approved", now `driver_verified` (F2-14): ONCE per
             * account. A driver re-approved after a suspension or a renewal is not newly verified,
             * and a second "you can publish now" would be noise. The push is queued after commit.
             */
            $already = Notification::query()
                ->where('user_id', $profile->user_id)
                ->where('type', NotificationType::DriverVerified->value)
                ->exists();

            if (! $already) {
                Notifier::send($profile->user, NotificationType::DriverVerified, data: [
                    'driverProfileId' => (string) $profile->getKey(),
                ]);
            }

            DB::afterCommit(fn () => DriverVerified::dispatch((string) $profile->user_id));

            return $profile;
        });
    }

    /**
     * @param  string  $reason  §10 makes this mandatory, and it is shown to the
     *                          applicant verbatim — so it has to say what to change
     */
    public function reject(DriverProfile $profile, AdminUser $reviewer, string $reason): DriverProfile
    {
        $this->assertDecidable($profile);

        if (trim($reason) === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'reason' => [__('validation.required', ['attribute' => 'reason'])],
            ]);
        }

        return DB::transaction(function () use ($profile, $reviewer, $reason): DriverProfile {
            $previous = $profile->status;

            // `rejected`, not a dead end: §16 story 3 has the applicant
            // resubmitting only the document that was wrong, so the state has
            // to be one that reopens editing.
            $profile->status = DriverProfileStatus::Rejected->value;
            $profile->reviewer_id = $reviewer->id;
            $profile->rejection_reason = $reason;
            $profile->save();

            $this->log($profile, $reviewer, VerificationLogAction::Reject, $previous, $reason);

            SecurityLog::record(SecurityEventType::DriverRejected, $profile->user, metadata: [
                'reviewer_id' => $reviewer->id,
            ]);

            /*
             * Feature 03 files §8: "documents rejected". 🔒 Without the reason: it is on the
             * application screen the push opens, not on a lock screen.
             */
            Notifier::send($profile->user, NotificationType::DriverDocumentsRejected, data: [
                'driverProfileId' => (string) $profile->getKey(),
            ]);

            return $profile;
        });
    }

    public function rejectVehicle(
        DriverProfile $profile,
        Vehicle $vehicle,
        AdminUser $reviewer,
        VehicleRejectedItem $item,
        string $reason,
        ?RejectionCode $code = null,
        ?string $side = null,
    ): DriverProfile {
        $this->assertDecidable($profile);

        if (trim($reason) === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'reason' => [__('validation.required', ['attribute' => 'reason'])],
            ]);
        }

        return DB::transaction(function () use ($profile, $vehicle, $reviewer, $item, $reason, $code, $side): DriverProfile {
            $previous = $profile->status;
            $previousVehicleStatus = $vehicle->verification_status;

            $vehicle->forceFill([
                'verification_status' => VehicleVerificationStatus::Rejected->value,
                'rejected_item' => $item->value,
                'rejection_reason' => $reason,
                'rejection_code' => ($code ?? RejectionCode::Other)->value,
                'rejection_side' => $side,
            ])->save();

            VerificationLog::create([
                'entity_type' => 'vehicle',
                'entity_id' => $vehicle->id,
                'admin_id' => $reviewer->id,
                'action' => VerificationLogAction::Reject->value,
                'old_value' => ['verification_status' => $previousVehicleStatus?->value],
                'new_value' => [
                    'verification_status' => VehicleVerificationStatus::Rejected->value,
                    'rejected_item' => $item->value,
                ],
                'reason' => $reason,
            ]);

            $profile->status = DriverProfileStatus::Rejected->value;
            $profile->reviewer_id = $reviewer->id;
            $profile->rejection_reason = $reason;
            $profile->save();

            $this->log($profile, $reviewer, VerificationLogAction::Reject, $previous, $reason);

            SecurityLog::record(SecurityEventType::DriverRejected, $profile->user, metadata: [
                'reviewer_id' => $reviewer->id,
            ]);

            $user = $profile->user;
            $label = __('notifications.driver_items.'.$item->value, [], $user->preferred_language ?: config('app.locale'));

            Notifier::send($user, NotificationType::DriverItemRejected, params: ['item' => $label], data: [
                'itemKey' => $item->value,
                'rejectionReason' => $reason,
            ]);

            return $profile;
        });
    }

    /**
     * Suspending an already-approved driver — a safety decision rather than a
     * verification one, so it applies from any state except draft.
     */
    public function suspend(DriverProfile $profile, AdminUser $reviewer, string $reason): DriverProfile
    {
        return DB::transaction(function () use ($profile, $reviewer, $reason): DriverProfile {
            $profile = DriverProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();

            if (! DriverApplicationState::isSuspendable($profile->status)) {
                throw DomainException::of(ErrorCode::DriverApplicationLocked);
            }

            $previous = $profile->status;

            $profile->status = DriverProfileStatus::Suspended->value;
            $profile->reviewer_id = $reviewer->id;
            $profile->rejection_reason = $reason;
            $profile->save();

            // The vehicles go too: a suspended driver whose car is still
            // approved could otherwise keep carrying passengers through any
            // code path that checks only the vehicle.
            $profile->vehicles()->get()->each(function (Vehicle $vehicle): void {
                $vehicle->forceFill([
                    'verification_status' => VehicleVerificationStatus::Suspended->value,
                    'is_active' => false,
                ])->save();
            });

            $this->log($profile, $reviewer, VerificationLogAction::Suspend, $previous, $reason);

            $this->commutes->stopDriverOffers($profile, CommuteOperationReason::DriverSuspended);

            SecurityLog::record(SecurityEventType::DriverSuspended, $profile->user, metadata: [
                'reviewer_id' => $reviewer->id,
            ]);

            Notifier::send($profile->user, NotificationType::DriverSuspended, data: [
                'driverProfileId' => (string) $profile->getKey(),
            ]);

            return $profile;
        });
    }

    private function assertDecidable(DriverProfile $profile): void
    {
        if (! DriverApplicationState::isDecidable($profile->status)) {
            throw DomainException::of(ErrorCode::DriverApplicationLocked);
        }
    }

    /**
     * §12: who decided, when, the old value, the new value, and why. Written
     * inside the caller's transaction so a decision and its record cannot
     * exist apart.
     */
    private function log(
        DriverProfile $profile,
        AdminUser $reviewer,
        VerificationLogAction $action,
        DriverProfileStatus $previous,
        ?string $reason,
    ): void {
        VerificationLog::create([
            'entity_type' => 'driver_profile',
            'entity_id' => $profile->user_id,
            'admin_id' => $reviewer->id,
            'action' => $action->value,
            'old_value' => ['status' => $previous->value],
            'new_value' => ['status' => $profile->status->value],
            'reason' => $reason,
        ]);
    }
}
