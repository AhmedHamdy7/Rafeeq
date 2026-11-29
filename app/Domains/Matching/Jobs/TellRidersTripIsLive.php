<?php

namespace App\Domains\Matching\Jobs;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class TellRidersTripIsLive implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const int BATCH = 500;

    /**
     * @param  list<string>  $demandIds
     */
    public function __construct(public string $commuteId, public array $demandIds, public bool $wayBack) {}

    public function handle(): void
    {
        $offer = CommuteOffer::query()->find($this->commuteId);

        if ($offer === null) {
            return;
        }

        $returnLive = CommuteOffer::query()->where('return_of_commute_id', $offer->id)->exists();
        $wayBackIds = DemandTrip::query()->where('cluster_key', $offer->source_cluster_key)->value('way_back_demand_ids');
        $wayBackIds = is_string($wayBackIds) ? (array) json_decode($wayBackIds, true) : (array) ($wayBackIds ?? []);

        CommuteDemand::query()
            ->whereKey($this->demandIds)
            ->where('status', CommuteDemandStatus::Active->value)
            ->with('passenger')
            ->chunkById(self::BATCH, function ($demands) use ($offer, $returnLive): void {
                foreach ($demands as $demand) {
                    if ($demand->passenger === null) {
                        continue;
                    }

                    $type = $this->wayBack ? NotificationType::WayBackLiveForYou : NotificationType::TripLiveForYou;
                    $hasWayBack = $demand->paired_demand_id !== null;

                    Notifier::send($demand->passenger, $type, data: [
                        'commuteId' => (string) ($this->wayBack ? CommuteOffer::query()->where('return_of_commute_id', $offer->id)->value('id') : $offer->id),
                        'demandId' => (string) $demand->id,
                        'wayBackOffered' => ! $hasWayBack || $returnLive ? '1' : '0',
                        'direction' => $this->wayBack ? CommuteDirection::Return->value : CommuteDirection::Going->value,
                    ], dedupeKey: "{$type->value}:{$offer->id}:{$demand->id}");
                }
            });
    }
}
