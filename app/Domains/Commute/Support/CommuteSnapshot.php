<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteRule;
use App\Domains\Commute\Models\CommuteSchedule;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Matching\Support\TripPageSnapshot;
use App\Domains\Verification\Models\UserVerification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class CommuteSnapshot
{
    public const int TTL_SECONDS = 60;

    public const array RELATIONS = [
        'locations.place',
        'schedule',
        'rules',
        'vehicle',
        'vehicleSchedule.vehicle',
        'driverProfile.user.stats',
        'driverProfile.user.verifications',
        'returnCommute.schedule',
        'returnCommute.weekdaySchedules',
    ];

    public static function offer(string $id): ?CommuteOffer
    {
        return self::many([$id])->get($id);
    }

    /**
     * @param  iterable<string>  $ids
     * @return Collection<string, CommuteOffer>
     */
    public static function many(iterable $ids): Collection
    {
        $ids = array_values(array_unique(array_map('strval', is_array($ids) ? $ids : iterator_to_array($ids))));
        $found = [];
        $missing = [];

        foreach ($ids as $id) {
            $cached = Cache::get(self::key($id));

            if ($cached instanceof CommuteOffer) {
                $found[$id] = clone $cached;
            } else {
                $missing[] = $id;
            }
        }

        if ($missing !== []) {
            foreach (CommuteOffer::query()->whereKey($missing)->with(self::RELATIONS)->get() as $offer) {
                $offer->driverProfile?->user?->setRelation('driverProfile', $offer->driverProfile);
                Cache::put(self::key((string) $offer->id), $offer, self::TTL_SECONDS);
                $found[(string) $offer->id] = clone $offer;
            }
        }

        return collect($found);
    }

    /**
     * @param  iterable<string>  $ids
     */
    public static function forget(iterable $ids): void
    {
        foreach ($ids as $id) {
            Cache::forget(self::key((string) $id));
            TripPageSnapshot::forget((string) $id);
        }
    }

    public static function register(): void
    {
        $byOffer = fn (CommuteOffer $offer) => self::forget(array_filter([(string) $offer->id, $offer->return_of_commute_id === null ? null : (string) $offer->return_of_commute_id]));
        CommuteOffer::saved($byOffer);
        CommuteOffer::deleted($byOffer);

        foreach ([CommuteLocation::class, CommuteRule::class, CommuteVehicleSchedule::class] as $model) {
            $model::saved(fn ($row) => self::forget([(string) $row->commute_offer_id]));
            $model::deleted(fn ($row) => self::forget([(string) $row->commute_offer_id]));
        }

        $byTimes = fn (CommuteSchedule|CommuteWeekdaySchedule $row) => self::forget(array_filter([
            (string) $row->commute_offer_id,
            CommuteOffer::query()->whereKey($row->commute_offer_id)->value('return_of_commute_id'),
        ]));

        foreach ([CommuteSchedule::class, CommuteWeekdaySchedule::class] as $model) {
            $model::saved($byTimes);
            $model::deleted($byTimes);
        }

        Vehicle::saved(fn (Vehicle $vehicle) => self::forget(CommuteOffer::query()->where('vehicle_id', $vehicle->id)->pluck('id')));

        $byDriver = fn (?string $userId) => $userId === null ? null : self::forget(CommuteOffer::query()->where('driver_profile_id', $userId)->pluck('id'));

        UserStat::saved(fn (UserStat $stat) => $byDriver((string) $stat->user_id));
        UserVerification::saved(fn (UserVerification $verification) => $byDriver((string) $verification->user_id));
        DriverProfile::saved(fn (DriverProfile $profile) => $byDriver((string) $profile->user_id));
        User::saved(function (User $user) use ($byDriver): void {
            if ($user->wasChanged(['public_first_name', 'full_name', 'gender', 'profile_photo_path'])) {
                $byDriver((string) $user->id);
            }
        });
    }

    private static function key(string $id): string
    {
        return "commute-snapshot:{$id}";
    }
}
