<?php

namespace App\Domains\Card\Support;

use App\Domains\Shared\Support\ReadConnection;
use Illuminate\Support\Facades\DB;

final class UserState
{
    public const string TABLE = 'user_state_versions';

    public static function ensure(string $userId): void
    {
        DB::connection(ReadConnection::primary())->table(self::TABLE)->insertOrIgnore(['user_id' => $userId, 'version' => 1]);
    }

    /**
     * @param  iterable<string|null>  $userIds
     */
    public static function bump(iterable $userIds): void
    {
        $ids = self::sorted($userIds);

        if ($ids === []) {
            return;
        }

        DB::connection(ReadConnection::primary())->table(self::TABLE)
            ->whereIn('user_id', $ids)
            ->orderBy('user_id')
            ->update(['version' => DB::raw('version + 1')]);
    }

    public static function version(string $userId, string $connection = ReadConnection::NAME): int
    {
        return (int) (DB::connection($connection)->table(self::TABLE)->where('user_id', $userId)->value('version') ?? 0);
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, int>
     */
    public static function versions(array $userIds): array
    {
        return DB::connection(ReadConnection::primary())->table(self::TABLE)
            ->whereIn('user_id', $userIds)
            ->pluck('version', 'user_id')
            ->map(fn ($version): int => (int) $version)
            ->all();
    }

    /**
     * @param  iterable<string|null>  $userIds
     * @return list<string>
     */
    public static function sorted(iterable $userIds): array
    {
        $ids = [];

        foreach ($userIds as $id) {
            if ($id !== null && $id !== '') {
                $ids[(string) $id] = true;
            }
        }

        $ids = array_keys($ids);
        sort($ids, SORT_STRING);

        return $ids;
    }
}
