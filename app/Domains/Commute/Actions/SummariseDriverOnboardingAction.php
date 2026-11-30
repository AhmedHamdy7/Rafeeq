<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Support\SeatPricing;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserPlace;

final readonly class SummariseDriverOnboardingAction
{
    public function __construct(private GeoQueryEngine $geo) {}

    /**
     * @return array{typicalSeatPiastres: int, keepPiastres: int}|null
     */
    public function execute(User $user): ?array
    {
        $saved = UserPlace::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [UserPlaceKind::Home->value, UserPlaceKind::Work->value])
            ->get()
            ->keyBy(fn (UserPlace $place): string => $place->kind->value);

        $home = $saved->get(UserPlaceKind::Home->value)?->coordinate();
        $work = $saved->get(UserPlaceKind::Work->value)?->coordinate();

        if ($home === null || $work === null || SaveCommuteRouteAction::sameSpot($this->geo, $home, $work)) {
            return null;
        }

        $car = Vehicle::query()
            ->where('driver_profile_id', $user->id)
            ->where('is_active', true)
            ->whereNotNull('approved_seats')
            ->first();

        $metres = $this->geo->routeBetween($home, $work)->distance->metres;
        $quote = SeatPricing::quote((int) $metres, $car);

        return [
            'typicalSeatPiastres' => $quote->seatPricePiastres,
            'keepPiastres' => $quote->driverSharePiastres,
        ];
    }
}
