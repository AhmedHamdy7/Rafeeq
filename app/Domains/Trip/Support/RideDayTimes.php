<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Actions\NotifyMatchingDemandsAction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class RideDayTimes
{
    public static function plannedPickup(Booking $booking, ScheduledTrip $trip, Collection $stops): ?CarbonImmutable
    {
        $at = PickupTime::fromStops($booking->setRelation('scheduledTrip', $trip), $stops);

        return $at?->addMinutes((int) $trip->running_late_minutes);
    }

    public static function driverStart(ScheduledTrip $trip): ?CarbonImmutable
    {
        return $trip->departure_at === null
            ? null
            : CarbonImmutable::instance($trip->departure_at)->addMinutes((int) $trip->running_late_minutes);
    }

    public static function local(ScheduledTrip $trip, ?CarbonImmutable $at): ?string
    {
        if ($at === null) {
            return null;
        }

        $timezone = $trip->relationLoaded('commuteSchedule') && $trip->commuteSchedule !== null
            ? $trip->commuteSchedule->timezone
            : EveningCheck::TIMEZONE;

        return $at->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    public static function clock(?CarbonImmutable $at): string
    {
        return $at === null ? '' : $at->setTimezone(EveningCheck::TIMEZONE)->format('H:i');
    }

    public static function clockFor(?CarbonImmutable $at, ?User $reader): string
    {
        return $at === null ? '' : NotifyMatchingDemandsAction::clockFor(self::clock($at), $reader?->preferred_language ?: (string) config('app.locale'));
    }
}
