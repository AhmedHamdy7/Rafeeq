<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\PausedRider;
use App\Domains\Commute\Models\ScheduledTrip;
use Illuminate\Support\Collection;

final class DriverPause
{
    /**
     * @param  Collection<int, CommuteOffer>  $held
     * @return array{commuteId: string, state: string, from: string|null, toldRiders: list<array{firstName: string}>}|null
     */
    public static function summary(Collection $held): ?array
    {
        $pausing = $held->first(fn (CommuteOffer $offer): bool => $offer->intake === CommuteIntake::PausedForPause && $offer->operation === CommuteOperation::Running);
        $paused = $held->first(fn (CommuteOffer $offer): bool => $offer->operation === CommuteOperation::Paused);
        $offer = $pausing ?? $paused;

        if ($offer === null) {
            return null;
        }

        return [
            'commuteId' => (string) $offer->getKey(),
            'state' => $pausing !== null ? 'pausing' : 'paused',
            'from' => $offer->paused_from?->toDateString(),
            'toldRiders' => $pausing !== null ? self::toldWhilePausing($offer) : self::paused($offer),
        ];
    }

    /**
     * @return list<array{firstName: string}>
     */
    private static function toldWhilePausing(CommuteOffer $offer): array
    {
        $from = $offer->paused_from?->toDateString();

        return Booking::query()
            ->where('status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->whereIn('commute_offer_id', TripPair::of($offer)->ids())
                ->where('departure_at', '>', now())
                ->when($from !== null, fn ($trips) => $trips->whereDate('trip_date', '>=', $from))
                ->select('id'))
            ->with('passenger:id,public_first_name')
            ->get(['id', 'passenger_user_id'])
            ->unique('passenger_user_id')
            ->map(fn (Booking $booking): array => ['firstName' => (string) ($booking->passenger?->public_first_name ?? '')])
            ->values()
            ->all();
    }

    /**
     * @return list<array{firstName: string}>
     */
    private static function paused(CommuteOffer $offer): array
    {
        return PausedRider::query()
            ->whereIn('commute_offer_id', TripPair::of($offer)->ids())
            ->with('passenger:id,public_first_name')
            ->get()
            ->unique('passenger_user_id')
            ->map(fn (PausedRider $rider): array => ['firstName' => (string) ($rider->passenger?->public_first_name ?? '')])
            ->values()
            ->all();
    }
}
