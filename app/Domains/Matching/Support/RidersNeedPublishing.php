<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Matching\Jobs\RefreshDemandPoints;
use App\Domains\Matching\Jobs\TellRidersTripIsLive;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\DemandTrip;

final class RidersNeedPublishing
{
    public static function register(): void
    {
        CommuteDemand::saved(fn () => RefreshDemandPoints::dispatch()->afterCommit());
        CommuteDemand::deleted(fn () => RefreshDemandPoints::dispatch()->afterCommit());

        CommuteOffer::saved(function (CommuteOffer $offer): void {
            if (! $offer->wasChanged('status') || $offer->status !== CommuteOfferStatus::Active) {
                return;
            }

            if ($offer->source_demand_ids !== null && $offer->riders_told_at === null) {
                CommuteOffer::query()->whereKey($offer->id)->update(['riders_told_at' => now()]);
                TellRidersTripIsLive::dispatch((string) $offer->id, array_values((array) $offer->source_demand_ids), false)->afterCommit();

                return;
            }

            if ($offer->return_of_commute_id === null) {
                return;
            }

            $going = CommuteOffer::query()->whereKey($offer->return_of_commute_id)->first(['id', 'source_cluster_key', 'riders_told_at']);

            if ($going?->source_cluster_key === null || $going->riders_told_at === null) {
                return;
            }

            $wayBack = (array) (DemandTrip::query()->whereKey($going->source_cluster_key)->first()?->way_back_demand_ids ?? []);

            if ($wayBack !== []) {
                TellRidersTripIsLive::dispatch((string) $going->id, array_values($wayBack), true)->afterCommit();
            }
        });
    }
}
