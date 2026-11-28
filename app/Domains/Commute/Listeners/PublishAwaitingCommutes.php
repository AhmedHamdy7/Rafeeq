<?php

namespace App\Domains\Commute\Listeners;

use App\Domains\Commute\Actions\PublishCommuteOfferAction;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Driver\Events\DriverVerified;
use App\Domains\Shared\Exceptions\DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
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
                $this->publish->execute($offer);
            } catch (DomainException $e) {
                Log::info('An awaiting trip could not go live on verification.', [
                    'commute_offer_id' => $offer->id,
                    'code' => $e->errorCode->value,
                ]);
            }
        }
    }
}
