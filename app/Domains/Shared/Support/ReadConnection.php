<?php

namespace App\Domains\Shared\Support;

use Illuminate\Support\Facades\DB;

final class ReadConnection
{
    public const string NAME = 'read';

    public static function primary(): string
    {
        $default = (string) config('database.default');

        return $default === self::NAME ? (string) config('database.primary', 'mysql') : $default;
    }

    public static function run(callable $callback): mixed
    {
        return DB::usingConnection(self::NAME, $callback);
    }
}
