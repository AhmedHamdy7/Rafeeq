<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Card\Support\UserState;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

final readonly class SaveUserPlaceAction
{
    /**
     * @param  array{kind?: string, name?: string, label?: string|null, areaLabel?: string|null, lat?: float, lng?: float, placeId?: string|null}  $input
     */
    public function execute(User $user, array $input, ?UserPlace $place = null): UserPlace
    {
        return DB::transaction(function () use ($user, $input, $place): UserPlace {
            User::query()->whereKey($user->id)->lockForUpdate()->first(['id']);

            $place ??= new UserPlace(['user_id' => $user->id]);
            $kind = isset($input['kind']) ? UserPlaceKind::from($input['kind']) : $place->kind;

            if ($kind->isSingle()) {
                $taken = UserPlace::query()
                    ->where('user_id', $user->id)
                    ->where('kind', $kind->value)
                    ->when($place->exists, fn ($query) => $query->whereKeyNot($place->id))
                    ->value('id');

                if ($taken !== null) {
                    throw DomainException::of(ErrorCode::PlaceKindTaken, fields: ['placeId' => [(string) $taken]]);
                }
            }

            $place->fill(array_filter([
                'kind' => $kind,
                'name' => $input['name'] ?? ($place->exists ? null : self::defaultName($kind)),
                'lat' => $input['lat'] ?? null,
                'lng' => $input['lng'] ?? null,
            ], fn ($value): bool => $value !== null));

            foreach (['label' => 'label', 'areaLabel' => 'area_label', 'placeId' => 'place_id'] as $key => $column) {
                if (array_key_exists($key, $input)) {
                    $place->{$column} = $input[$key];
                }
            }

            $place->save();
            UserState::bump([$user->id]);

            return $place;
        });
    }

    private static function defaultName(UserPlaceKind $kind): string
    {
        return match ($kind) {
            UserPlaceKind::Home => 'Home',
            UserPlaceKind::Work => 'Work',
            UserPlaceKind::Other => 'Place',
        };
    }
}
