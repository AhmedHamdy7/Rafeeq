<?php

namespace App\Domains\Card\ValueObjects;

use Carbon\CarbonInterface;

final readonly class HomeCandidate
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public string $kind,
        public ?string $id,
        public Card $card,
        public ?CarbonInterface $sortAt = null,
        public array $extra = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'id' => $this->id,
            'card' => $this->card->toArray(),
            ...$this->extra,
        ];
    }
}
