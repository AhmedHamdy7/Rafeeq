<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Enums\Weekday;

final class CarOnDay
{
    public static function for(CommuteOffer $offer, ?ScheduledTrip $trip): ?Vehicle
    {
        $current = $offer->vehicle;

        if ($trip === null || ! $offer->relationLoaded('vehicleSchedule') || $offer->vehicleSchedule->isEmpty()) {
            return $current;
        }

        $date = $trip->trip_date->toDateString();
        $weekday = Weekday::of($trip->trip_date);

        $row = $offer->vehicleSchedule
            ->filter(fn (CommuteVehicleSchedule $entry): bool => $entry->weekday === $weekday && $entry->from_date->toDateString() <= $date)
            ->sortByDesc(fn (CommuteVehicleSchedule $entry): string => $entry->from_date->toDateString())
            ->first();

        return $row?->relationLoaded('vehicle') && $row->vehicle !== null ? $row->vehicle : $current;
    }
}
