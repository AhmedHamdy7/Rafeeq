<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Support\PaperReminders;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\UserVerification;
use Carbon\CarbonImmutable;

final readonly class WarnExpiringLicencesAction
{
    public function sweep(): int
    {
        $now = CarbonImmutable::now();
        $sent = 0;

        UserVerification::query()
            ->where('type', VerificationType::DrivingLicence->value)
            ->where('status', VerificationStatus::Approved->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->addDays(PaperReminders::firstDays()))
            ->with('user')
            ->orderBy('id')
            ->chunkById(200, function ($licences) use (&$sent): void {
                foreach ($licences as $licence) {
                    $warnedFor = $licence->getRawOriginal('expiry_warned_for');
                    $stage = PaperReminders::due($warnedFor === null ? null : CarbonImmutable::parse((string) $warnedFor), $licence->getRawOriginal('expiry_warned_days') === null ? null : (int) $licence->getRawOriginal('expiry_warned_days'), $licence->expires_at);

                    if ($licence->user === null || $stage === null) {
                        continue;
                    }

                    $claimed = UserVerification::query()
                        ->whereKey($licence->getKey())
                        ->where(fn ($query) => $query
                            ->whereNull('expiry_warned_for')
                            ->orWhereColumn('expiry_warned_for', '!=', 'expires_at')
                            ->orWhereNull('expiry_warned_days')
                            ->orWhere('expiry_warned_days', '>', $stage))
                        ->update(['expiry_warned_for' => $licence->expires_at, 'expiry_warned_days' => $stage]);

                    if ($claimed === 0) {
                        continue;
                    }

                    $daysLeft = PaperReminders::daysLeft($licence->expires_at);

                    Notifier::send($licence->user, NotificationType::DriverItemExpiring, params: [
                        'date' => $licence->expires_at->toDateString(),
                        'item' => __('notifications.driver_items.driving_licence', [], $licence->user->preferred_language ?: config('app.locale')),
                    ], data: [
                        'itemKey' => 'driving_licence',
                        'expiresAt' => $licence->expires_at->toIso8601String(),
                        'daysLeft' => (string) $daysLeft,
                    ], dedupeKey: "driver_item_expiring:licence:{$licence->getKey()}:{$licence->expires_at->toDateString()}:{$stage}");

                    $sent++;
                }
            });

        return $sent;
    }
}
