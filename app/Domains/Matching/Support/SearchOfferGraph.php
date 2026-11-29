<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteSchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteSnapshot;
use Illuminate\Database\Eloquent\Collection;

final class SearchOfferGraph
{
    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @return Collection<int, ScheduledTrip>
     */
    public static function attach(Collection $trips): Collection
    {
        $offers = CommuteSnapshot::many($trips->pluck('commute_offer_id')->map(fn ($id): string => (string) $id));

        $offers->each(fn (CommuteOffer $offer) => $offer->driverProfile?->user?->setRelation('driverProfile', $offer->driverProfile->withoutRelations()));

        $trips = $trips->filter(fn (ScheduledTrip $trip): bool => $offers->has((string) $trip->commute_offer_id))->values();
        $stale = [];

        foreach ($trips as $trip) {
            $offer = $offers->get((string) $trip->commute_offer_id);
            $trip->setRelation('commuteOffer', $offer);

            if ($offer->schedule?->id === $trip->commute_schedule_id) {
                $trip->setRelation('commuteSchedule', $offer->schedule);
            } else {
                $stale[] = $trip;
            }
        }

        if ($stale !== []) {
            $schedules = CommuteSchedule::query()->whereKey(array_map(fn (ScheduledTrip $trip) => $trip->commute_schedule_id, $stale))->get()->keyBy('id');

            foreach ($stale as $trip) {
                $trip->setRelation('commuteSchedule', $schedules->get($trip->commute_schedule_id));
            }
        }

        return $trips;
    }
}
