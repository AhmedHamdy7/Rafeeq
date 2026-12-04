<?php

namespace App\Domains\Commute\Listeners;

use App\Domains\Commute\Actions\PublishCommuteOfferAction;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Events\DriverVerified;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Exceptions\DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class PublishAwaitingCommutes implements ShouldQueue
{
    public bool $afterCommit = true;

    public int $tries = 3;

    public function __construct(private readonly PublishCommuteOfferAction $publish) {}

    public function handle(DriverVerified $event): void
    {
        $awaiting = CommuteOffer::query()
            ->where('driver_profile_id', $event->driverUserId)
            ->where('status', CommuteOfferStatus::AwaitingVerification->value)
            ->orderByRaw('direction = ?', [CommuteDirection::Return->value])
            ->orderBy('id')
            ->get();

        foreach ($awaiting as $offer) {
            $offer->refresh();

            if ($offer->status !== CommuteOfferStatus::AwaitingVerification) {
                continue;
            }

            try {
                $this->attachApprovedCar($offer);
                CommuteGuards::clearAcOnOffer($offer, $offer->vehicle()->first());
                $this->publish->execute($offer->refresh());
            } catch (DomainException $e) {
                Log::info('An awaiting trip could not go live on verification.', [
                    'commute_offer_id' => $offer->id,
                    'code' => $e->errorCode->value,
                ]);
            }
        }
    }

    private function attachApprovedCar(CommuteOffer $offer): void
    {
        if ($offer->vehicle_id !== null) {
            return;
        }

        $vehicle = Vehicle::query()
            ->where('driver_profile_id', $offer->driver_profile_id)
            ->where('verification_status', VehicleVerificationStatus::Approved->value)
            ->whereNotNull('approved_seats')
            ->orderByDesc('is_active')
            ->latest()
            ->first();

        if ($vehicle === null) {
            return;
        }

        DB::transaction(function () use ($offer, $vehicle): void {
            if (! $vehicle->is_active) {
                $vehicle->forceFill(['is_active' => true])->save();
            }

            $seats = (int) $vehicle->approved_seats;

            $offer->forceFill([
                'vehicle_id' => $vehicle->id,
                'seats_total' => min((int) ($offer->seats_total ?? $seats), $seats),
            ])->save();

            $offer->weekdaySchedules()->where('seats_total', '>', $seats)->update(['seats_total' => $seats]);
        });

        $offer->refresh();
    }
}
