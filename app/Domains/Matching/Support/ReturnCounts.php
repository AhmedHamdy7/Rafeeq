<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use Illuminate\Support\Facades\DB;

/**
 * "· 3 rides back": how many days of a going trip's linked way back she could still book in the
 * next week. One query for a whole results page.
 */
final class ReturnCounts
{
    public const int DAYS = 7;

    /**
     * @param  list<string>  $goingIds
     * @return array<string, int>
     */
    public static function for(array $goingIds): array
    {
        if ($goingIds === []) {
            return [];
        }

        return DB::table('scheduled_trips')
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->whereIn('commute_offers.return_of_commute_id', array_values(array_unique($goingIds)))
            ->where('commute_offers.status', CommuteOfferStatus::Active->value)
            ->where('scheduled_trips.status', ScheduledTripStatus::Scheduled->value)
            ->whereBetween('scheduled_trips.departure_at', [now(), now()->addDays(self::DAYS)])
            ->whereColumn('scheduled_trips.seats_taken', '<', 'scheduled_trips.seats_total')
            ->groupBy('commute_offers.return_of_commute_id')
            ->selectRaw('commute_offers.return_of_commute_id as going_id, count(*) as days')
            ->pluck('days', 'going_id')
            ->map(fn ($days): int => (int) $days)
            ->all();
    }
}
