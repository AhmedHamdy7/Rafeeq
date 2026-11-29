<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\UserPlace;

final readonly class PrefillDraftRouteAction
{
    public function __construct(private SaveCommuteRouteAction $route) {}

    public function execute(CommuteOffer $draft): void
    {
        $saved = UserPlace::query()
            ->where('user_id', $draft->driver_profile_id)
            ->whereIn('kind', [UserPlaceKind::Home->value, UserPlaceKind::Work->value])
            ->get()
            ->keyBy(fn (UserPlace $place): string => $place->kind->value);

        $kinds = $draft->direction === CommuteDirection::Return
            ? [UserPlaceKind::Work, UserPlaceKind::Home]
            : [UserPlaceKind::Home, UserPlaceKind::Work];

        $this->route->prefill(
            $draft,
            origin: $saved->get($kinds[0]->value),
            destination: $saved->get($kinds[1]->value),
        );
    }
}
