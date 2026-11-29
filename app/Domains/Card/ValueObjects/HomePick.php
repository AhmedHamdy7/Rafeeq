<?php

namespace App\Domains\Card\ValueObjects;

final readonly class HomePick
{
    public function __construct(
        public string $label,
        public int $seeAllCount,
        public HomeCandidate $homeCard,
        public ?array $stack = null,
    ) {}

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function toArray(array $extra = []): array
    {
        return [
            'label' => $this->label,
            'seeAllCount' => $this->seeAllCount,
            'homeCard' => [...$this->homeCard->toArray(), 'stack' => $this->stack],
            ...$extra,
        ];
    }
}
