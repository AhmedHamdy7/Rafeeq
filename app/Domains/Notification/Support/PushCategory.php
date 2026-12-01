<?php

namespace App\Domains\Notification\Support;

/**
 * The iOS notification category (`aps.category`) for a push the app shows buttons on. iOS draws the
 * buttons only when the category matches one the app registered (AppPushActions.darwinCategory), so
 * these ids are the push types the app registers, and a seat request only when it fits.
 */
final class PushCategory
{
    public const array WITH_BUTTONS = [
        'pickup_suggested',
        'seat_offered',
        'evening_check',
        'leave_now',
        'driver_running_late',
        'leave_now_driver',
        'time_change_received',
        'time_change_reminder',
    ];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function for(array $data): ?string
    {
        $type = (string) ($data['type'] ?? '');

        if (in_array($type, self::WITH_BUTTONS, true)) {
            return $type;
        }

        $fits = in_array((string) ($data['fits'] ?? ''), ['1', 'true'], true);

        return $type === 'seat_requested' && $fits && ! empty($data['seatRequestId']) ? 'seat_requested' : null;
    }
}
