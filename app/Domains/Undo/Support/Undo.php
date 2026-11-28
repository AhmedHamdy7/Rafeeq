<?php

namespace App\Domains\Undo\Support;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Identity\Models\User;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

final class Undo
{
    public static function seconds(): int
    {
        return max(1, (int) PlatformSetting::value('ui.undo_seconds', config('rafeeq.ui.undo_seconds')));
    }

    /**
     * @template T
     *
     * @param  Closure(): array{0: T, 1: array<string, mixed>}  $work
     * @return array{0: T, 1: UndoToken}
     */
    public static function run(User $user, UndoableAction $action, Closure $work): array
    {
        $window = UndoWindow::open(CarbonImmutable::now()->addSeconds(self::seconds()));

        try {
            [$result, $payload] = $work();
        } finally {
            $window->close();
        }

        $token = new UndoToken;
        $token->forceFill([
            'id' => (string) Str::ulid(),
            'token' => Str::random(48),
            'user_id' => $user->id,
            'action' => $action->value,
            'payload_json' => [...$payload, 'outboxEventIds' => $window->outboxEventIds()],
            'until' => $window->until,
            'created_at' => CarbonImmutable::now(),
        ])->save();

        return [$result, $token];
    }
}
