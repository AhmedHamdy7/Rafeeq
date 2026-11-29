<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Support\Outbox;

final class CardChanges
{
    /** @var array<string, array{userId: string, kind: CardKind, id: string}> */
    private array $changes = [];

    private static ?self $batch = null;

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function batch(callable $work): mixed
    {
        if (self::$batch !== null) {
            return $work();
        }

        self::$batch = new self;

        try {
            $result = $work();
            $collected = self::$batch;
        } finally {
            self::$batch = null;
        }

        $collected->flush();

        return $result;
    }

    public static function of(?string $userId, CardKind $kind, ?string $id): self
    {
        return (new self)->add($userId, $kind, $id);
    }

    public function add(?string $userId, CardKind $kind, ?string $id): self
    {
        if ($userId !== null && $userId !== '' && $id !== null && $id !== '') {
            $this->changes["{$userId}|{$kind->value}|{$id}"] = ['userId' => $userId, 'kind' => $kind, 'id' => $id];
        }

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function flush(): void
    {
        if ($this->changes === []) {
            return;
        }

        if (self::$batch !== null && self::$batch !== $this) {
            self::$batch->changes += $this->changes;
            $this->changes = [];

            return;
        }

        $changes = $this->changes;
        $this->changes = [];

        $users = UserState::sorted(array_column($changes, 'userId'));

        UserState::bump($users);

        $versions = UserState::versions($users);

        foreach ($changes as $change) {
            $version = $versions[$change['userId']] ?? 0;

            Outbox::record(
                OutboxEventType::CardUpdated,
                Outbox::userChannel($change['userId']),
                ['kind' => $change['kind']->value, 'id' => $change['id']],
                "card:{$change['userId']}:{$change['kind']->value}:{$change['id']}:{$version}",
            );
        }
    }
}
