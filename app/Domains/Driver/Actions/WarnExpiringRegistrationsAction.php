<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Driver\Support\PaperReminders;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class WarnExpiringRegistrationsAction
{
    public function sweep(): int
    {
        $now = CarbonImmutable::now();
        $sent = 0;

        $documents = VehicleDocument::query()
            ->whereIn('type', VehicleDocument::REGISTRATION_TYPES)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->addDays(PaperReminders::firstDays()))
            ->whereHas('vehicle', fn ($query) => $query->where('verification_status', VehicleVerificationStatus::Approved->value))
            ->with('vehicle.driverProfile.user')
            ->orderBy('expires_at')
            ->get()
            ->unique('vehicle_id');

        foreach ($documents as $document) {
            $stage = PaperReminders::due($document->expiry_warned_for, $document->expiry_warned_days === null ? null : (int) $document->expiry_warned_days, $document->expires_at);

            if ($stage === null) {
                continue;
            }

            VehicleDocument::query()
                ->where('vehicle_id', $document->vehicle_id)
                ->whereIn('type', VehicleDocument::REGISTRATION_TYPES)
                ->whereNotNull('expires_at')
                ->update(['expiry_warned_for' => DB::raw('expires_at'), 'expiry_warned_days' => $stage]);

            $driver = $document->vehicle?->driverProfile?->user;

            if ($driver === null) {
                continue;
            }

            Notifier::send($driver, NotificationType::DriverItemExpiring, params: [
                'date' => $document->expires_at->toDateString(),
                'item' => __('notifications.driver_items.vehicle_registration', [], $driver->preferred_language ?: config('app.locale')),
            ], data: [
                'itemKey' => 'vehicle_registration',
                'vehicleId' => (string) $document->vehicle_id,
                'expiresAt' => $document->expires_at->toIso8601String(),
                'daysLeft' => (string) PaperReminders::daysLeft($document->expires_at),
            ], dedupeKey: "driver_item_expiring:registration:{$document->vehicle_id}:{$document->expires_at->toDateString()}:{$stage}");

            $sent++;
        }

        return $sent;
    }
}
