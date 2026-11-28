<?php

namespace App\Domains\Undo\Support;

use Carbon\CarbonImmutable;

final class UndoWindow
{
    /** @var list<self> */
    private static array $open = [];

    /** @var list<string> */
    private array $outboxEventIds = [];

    private function __construct(public readonly CarbonImmutable $until) {}

    public static function open(CarbonImmutable $until): self
    {
        $window = new self($until);
        self::$open[] = $window;

        return $window;
    }

    public static function current(): ?self
    {
        return self::$open === [] ? null : self::$open[array_key_last(self::$open)];
    }

    public function close(): void
    {
        self::$open = array_values(array_filter(self::$open, fn (self $window): bool => $window !== $this));
    }

    public function captured(string $outboxEventId): void
    {
        $this->outboxEventIds[] = $outboxEventId;
    }

    /**
     * @return list<string>
     */
    public function outboxEventIds(): array
    {
        return $this->outboxEventIds;
    }
}
