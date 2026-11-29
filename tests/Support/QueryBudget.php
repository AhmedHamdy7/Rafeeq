<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

final class QueryBudget
{
    public const array GROWING_TABLES = [
        'bookings', 'seat_requests', 'seat_offers', 'scheduled_trips', 'commute_offers', 'notifications',
        'outbox_events', 'trip_locations', 'debt_entries', 'debt_accounts', 'match_notifications', 'commute_demands',
        'ratings', 'attendances', 'group_members', 'commute_groups', 'change_proposals', 'change_proposal_riders',
        'messages', 'conversations', 'search_histories', 'saved_searches', 'navigation_stops', 'trip_sessions',
        'trip_wait_timers', 'users', 'user_verifications', 'reliability_events', 'member_warnings', 'devices',
        'idempotency_keys', 'undo_tokens', 'user_state_versions', 'pickup_point_requests', 'group_absences',
        'unpaid_rides', 'live_activities', 'driver_earnings_daily', 'paused_riders', 'commute_swaps', 'waitlist_entries',
        'user_places', 'popular_destinations',
    ];

    /**
     * @return list<array{sql: string, bindings: array<int, mixed>}>
     */
    public static function capture(callable $callback): array
    {
        $queries = [];

        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });

        $callback();

        DB::getEventDispatcher()?->forget(QueryExecuted::class);

        return $queries;
    }

    /**
     * @param  list<array{sql: string, bindings: array<int, mixed>}>  $queries
     * @return list<array{sql: string, bindings: array<int, mixed>}>
     */
    public static function aggregateQueries(array $queries): array
    {
        return array_values(array_filter($queries, fn (array $q): bool => ! preg_match(
            '/personal_access_tokens|`user_state_versions`|insert into `(cache|cache_locks)`|from `(cache|cache_locks)`|delete from `(cache|cache_locks)`|update `users` set `last_seen|platform_settings|`devices`/',
            $q['sql'],
        )));
    }

    /**
     * @param  list<array{sql: string, bindings: array<int, mixed>}>  $queries
     * @return list<string>
     */
    public static function unindexedFullScans(array $queries): array
    {
        $problems = [];

        foreach ($queries as $query) {
            if (! preg_match('/^\s*select/i', $query['sql'])) {
                continue;
            }

            foreach (DB::select('EXPLAIN '.$query['sql'], $query['bindings']) as $row) {
                $row = (array) $row;
                $table = (string) ($row['table'] ?? '');

                if (($row['type'] ?? null) === 'ALL'
                    && in_array($table, self::GROWING_TABLES, true)
                    && ($row['possible_keys'] ?? null) === null) {
                    $problems[] = "{$table}: {$query['sql']}";
                }
            }
        }

        return array_values(array_unique($problems));
    }
}
