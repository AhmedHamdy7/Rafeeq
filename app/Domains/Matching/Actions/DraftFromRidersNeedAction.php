<?php

namespace App\Domains\Matching\Actions;

use App\Domains\Commute\Actions\CreateCommuteOfferAction;
use App\Domains\Commute\Actions\SaveCommuteRouteAction;
use App\Domains\Commute\Actions\SaveCommuteScheduleAction;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Matching\Support\TripsRidersNeed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class DraftFromRidersNeedAction
{
    public function __construct(
        private CreateCommuteOfferAction $create,
        private SaveCommuteRouteAction $route,
        private SaveCommuteScheduleAction $schedule,
    ) {}

    public function execute(DriverProfile $profile, DemandTrip $trip): CommuteOffer
    {
        return DB::transaction(function () use ($profile, $trip): CommuteOffer {
            $offer = $this->create->execute($profile, ['seatsTotal' => TripsRidersNeed::SEATS]);

            $pickups = [];

            foreach (array_slice($trip->pickups, 0, (int) config('rafeeq.commute.max_pickup_points', 3)) as $pickup) {
                $pickups[] = ['lat' => (float) $pickup['lat'], 'lng' => (float) $pickup['lng'], 'address' => $pickup['label'] ?? null];
            }

            $this->route->execute($offer, [
                'origin' => ['lat' => $trip->origin_lat, 'lng' => $trip->origin_lng, 'address' => $trip->origin_label],
                'destination' => ['lat' => $trip->dest_lat, 'lng' => $trip->dest_lng, 'address' => $trip->dest_label],
                'pickups' => $pickups,
            ]);

            $first = TripsRidersNeed::firstDrives($trip, 1)['dates'][0] ?? CarbonImmutable::tomorrow()->toDateString();

            $this->schedule->execute($offer->fresh(), [
                'daysMask' => $trip->days_mask,
                'promisedArrivalTime' => substr((string) $trip->arrive_by, 0, 5).':00',
                'startDate' => $first,
                'endDate' => CarbonImmutable::parse($first)->addMonths(4)->toDateString(),
            ]);

            $offer->forceFill(['source_cluster_key' => $trip->cluster_key, 'source_demand_ids' => $trip->demand_ids])->save();

            return $offer->fresh();
        });
    }
}
