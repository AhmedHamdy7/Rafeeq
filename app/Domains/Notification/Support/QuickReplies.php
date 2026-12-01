<?php

namespace App\Domains\Notification\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Matching\Actions\NotifyMatchingDemandsAction;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Support\RideDayTimes;
use App\Domains\Trip\Support\TripSettings;

final class QuickReplies
{
    public const string PASSENGER_LIVE = 'passenger_live';

    public const string DRIVER_LIVE = 'driver_live';

    public const string DRIVER_HELLO = 'driver_hello';

    public const array CONTEXTS = [self::PASSENGER_LIVE, self::DRIVER_LIVE, self::DRIVER_HELLO];

    /**
     * @return list<array{key: string, text: string}>
     */
    public static function for(string $context, Booking $booking, string $locale): array
    {
        $keys = array_keys((array) __("quick_replies.{$context}", [], 'en'));
        $params = self::params($booking, $locale);

        $replies = [];

        foreach ($keys as $key) {
            $replies[] = [
                'key' => (string) "{$context}.{$key}",
                'text' => (string) __("quick_replies.{$context}.{$key}", $params, $locale),
            ];
        }

        return $replies;
    }

    public static function contextFor(string $quickReplyKey): ?string
    {
        $context = explode('.', $quickReplyKey, 2)[0];

        return in_array($context, self::CONTEXTS, true) && trans()->has("quick_replies.{$quickReplyKey}", 'en') ? $context : null;
    }

    public static function mayUse(string $context, Booking $booking, string $senderId): bool
    {
        return $context === self::PASSENGER_LIVE
            ? $senderId === (string) $booking->passenger_user_id
            : $senderId === (string) $booking->driver_profile_id;
    }

    public static function render(string $quickReplyKey, Booking $booking, string $locale): string
    {
        return __("quick_replies.{$quickReplyKey}", self::params($booking, $locale), $locale);
    }

    /**
     * @return array<string, string>
     */
    private static function params(Booking $booking, string $locale): array
    {
        $booking->loadMissing(['passenger', 'scheduledTrip']);
        $trip = $booking->scheduledTrip;

        $stops = $trip === null ? collect() : NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->orderBy('sequence')
            ->get(['booking_id', 'kind', 'sequence', 'leg_duration_seconds']);

        $pickup = $trip === null ? null : RideDayTimes::plannedPickup($booking, $trip, $stops);

        return [
            'name' => (string) ($booking->passenger?->public_first_name ?? ''),
            'stop' => (string) ($booking->pickup_label ?? ''),
            'time' => $pickup === null ? '' : NotifyMatchingDemandsAction::clockFor(RideDayTimes::clock($pickup), $locale),
            'wait' => (string) intdiv(TripSettings::waitGraceSeconds(), 60),
        ];
    }
}
