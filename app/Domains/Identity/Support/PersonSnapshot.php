<?php

namespace App\Domains\Identity\Support;

use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Verification\Models\UserVerification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class PersonSnapshot
{
    public const int TTL_SECONDS = 60;

    /**
     * @param  iterable<string>  $ids
     * @return Collection<string, User>
     */
    public static function many(iterable $ids): Collection
    {
        $ids = array_values(array_unique(array_map('strval', is_array($ids) ? $ids : iterator_to_array($ids))));
        $found = [];
        $missing = [];

        foreach ($ids as $id) {
            $cached = Cache::get(self::key($id));

            if ($cached instanceof User) {
                $found[$id] = clone $cached;
            } else {
                $missing[] = $id;
            }
        }

        if ($missing !== []) {
            foreach (User::withTrashed()->whereKey($missing)->with(['stats', 'verifications'])->get() as $user) {
                Cache::put(self::key((string) $user->id), $user, self::TTL_SECONDS);
                $found[(string) $user->id] = clone $user;
            }
        }

        return collect($found);
    }

    public static function forget(?string $id): void
    {
        if ($id !== null) {
            Cache::forget(self::key($id));
        }
    }

    public static function register(): void
    {
        User::saved(fn (User $user) => self::forget((string) $user->id));
        User::deleted(fn (User $user) => self::forget((string) $user->id));
        UserStat::saved(fn (UserStat $stat) => self::forget((string) $stat->user_id));
        UserVerification::saved(fn (UserVerification $verification) => self::forget((string) $verification->user_id));
        UserVerification::deleted(fn (UserVerification $verification) => self::forget((string) $verification->user_id));
    }

    private static function key(string $id): string
    {
        return "person-snapshot:{$id}";
    }
}
