<?php

use App\Domains\Card\Support\UserState;
use App\Domains\Shared\Support\ReadConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('never deadlocks when two actions bump overlapping riders at once', function () {
    $primary = ReadConnection::primary();
    config(['database.connections.concurrency' => config("database.connections.{$primary}")]);

    $side = DB::connection('concurrency');
    $ids = array_map(fn (): string => strtolower((string) Str::ulid()), range(1, 30));

    $side->statement('SET FOREIGN_KEY_CHECKS=0');
    $side->table(UserState::TABLE)->insert(array_map(fn (string $id): array => ['user_id' => $id, 'version' => 1], $ids));

    $report = tempnam(sys_get_temp_dir(), 'bump');
    $children = [];

    foreach ([0, 1] as $worker) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            config(['database.connections.child' => config("database.connections.{$primary}"), 'database.default' => 'child']);
            $errors = 0;

            for ($i = 0; $i < 60; $i++) {
                $set = $ids;
                shuffle($set);
                $set = array_slice($set, 0, 20 + $worker * 5);

                try {
                    DB::connection('child')->transaction(fn () => UserState::bump($set));
                } catch (Throwable $e) {
                    if (str_contains($e->getMessage(), 'Deadlock') || str_contains($e->getMessage(), '1213')) {
                        $errors++;
                    }
                }
            }

            file_put_contents($report, "{$worker}:{$errors}\n", FILE_APPEND | LOCK_EX);
            posix_kill(getmypid(), SIGKILL);
        }

        $children[] = $pid;
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $lines = array_filter(explode("\n", (string) file_get_contents($report)));
    @unlink($report);

    $total = (int) $side->table(UserState::TABLE)->whereIn('user_id', $ids)->sum('version');
    $side->table(UserState::TABLE)->whereIn('user_id', $ids)->delete();
    $side->statement('SET FOREIGN_KEY_CHECKS=1');

    expect($lines)->toHaveCount(2)
        ->and(collect($lines)->map(fn (string $line): int => (int) explode(':', $line)[1])->sum())->toBe(0)
        ->and($total)->toBe(30 + 60 * 20 + 60 * 25);
})->skip(! function_exists('pcntl_fork'), 'needs pcntl');
