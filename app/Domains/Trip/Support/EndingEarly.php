<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Trip\Models\TripSession;
use Illuminate\Support\Facades\Cache;

/**
 * Riders who asked to get out before their drop-off on a run still under way (TEndEarly). The safe
 * stop is the one worked out when she asked, so reopening the app shows the same card the push did,
 * with no new routing call.
 */
final class EndingEarly
{
    private const int TTL_SECONDS = 6 * 3600;

    /**
     * @param  array{label: string|null, etaMinutes: int|null, lat: float, lng: float}|null  $safeStop
     */
    public static function remember(Booking $booking, ?array $safeStop): void
    {
        Cache::put(self::key((string) $booking->getKey()), $safeStop, self::TTL_SECONDS);
    }

    /**
     * @return list<array{bookingId: string, firstName: string|null, nextSafeStop: array{label: string|null, etaMinutes: int|null, lat: float, lng: float}|null, pricePiastres: int, navigateUrl: string|null}>
     */
    public static function for(TripSession $session): array
    {
        if (! $session->current_status->isUnderway()) {
            return [];
        }

        $list = [];

        $bookings = Booking::query()
            ->where('scheduled_trip_id', $session->scheduled_trip_id)
            ->where('status', BookingStatus::EndedEarly->value)
            ->with('passenger')
            ->orderBy('cancelled_at')
            ->get();

        foreach ($bookings as $booking) {
            $stop = Cache::get(self::key((string) $booking->getKey()));
            $stop = is_array($stop) ? $stop : null;

            $list[] = [
                'bookingId' => (string) $booking->getKey(),
                'firstName' => $booking->passenger?->public_first_name,
                'nextSafeStop' => $stop === null ? null : [
                    'label' => $stop['label'] ?? null,
                    'etaMinutes' => isset($stop['etaMinutes']) ? (int) $stop['etaMinutes'] : null,
                    'lat' => (float) $stop['lat'],
                    'lng' => (float) $stop['lng'],
                ],
                'pricePiastres' => (int) $booking->price_snapshot_piastres,
                'navigateUrl' => NextSafeStop::navigateUrl($stop),
            ];
        }

        return $list;
    }

    private static function key(string $bookingId): string
    {
        return "trip:ending-early:{$bookingId}";
    }
}
