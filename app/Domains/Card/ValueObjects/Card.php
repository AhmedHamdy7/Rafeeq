<?php

namespace App\Domains\Card\ValueObjects;

use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use Carbon\CarbonInterface;

final readonly class Card
{
    /**
     * @param  list<CardStep>  $steps
     */
    public function __construct(
        public CardTag $tag,
        public PassengerCardReason|DriverCardReason $reason,
        public int $stepIndex,
        public ?CardStep $stepLabel,
        public int $priority,
        public ?CarbonInterface $updatedAt,
        public array $steps = [CardStep::Requested, CardStep::Booked, CardStep::RideDay, CardStep::Done],
    ) {}

    /**
     * @return array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}
     */
    public function toArray(): array
    {
        return [
            'tag' => $this->tag->value,
            'reason' => $this->reason->value,
            'steps' => array_map(fn (CardStep $step): string => $step->value, $this->steps),
            'stepIndex' => $this->stepIndex,
            'stepLabel' => $this->stepLabel?->value,
            'priority' => $this->priority,
            'updatedAt' => $this->updatedAt?->toIso8601String(),
        ];
    }

    public function needsYou(): bool
    {
        return $this->tag === CardTag::NeedsYou;
    }
}
