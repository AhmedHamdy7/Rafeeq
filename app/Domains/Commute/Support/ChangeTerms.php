<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Shared\ValueObjects\DaysMask;

final readonly class ChangeTerms
{
    /**
     * @param  array<string, CommuteOffer>  $legs
     * @param  list<array<string, mixed>>|null  $pickupPoints
     */
    public function __construct(
        public CommuteOffer $offer,
        public array $legs,
        public string $effectiveFrom,
        public ?int $daysMask,
        public ?string $arriveBy,
        public ?string $leaveAt,
        public ?array $pickupPoints,
        public ?string $note = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(CommuteOffer $offer, array $input): self
    {
        $offer->loadMissing(['goingCommute', 'returnCommute']);

        $legs = [$offer->direction->value => $offer];
        $other = $offer->isReturn() ? $offer->goingCommute : $offer->returnCommute;

        if ($other !== null && $other->drives()) {
            $legs[$other->direction->value] = $other;
        }

        return new self(
            offer: $offer,
            legs: $legs,
            effectiveFrom: (string) $input['effectiveFrom'],
            daysMask: isset($input['daysMask']) ? (int) $input['daysMask'] : null,
            arriveBy: self::time($input['arriveByLocal'] ?? null),
            leaveAt: self::time($input['leaveAtLocal'] ?? null),
            pickupPoints: isset($input['pickupPoints']) && is_array($input['pickupPoints']) ? array_values($input['pickupPoints']) : null,
            note: isset($input['note']) ? (string) $input['note'] : null,
        );
    }

    public static function fromProposal(ChangeProposal $proposal): self
    {
        $changes = $proposal->changes ?? [];

        return new self(
            offer: $proposal->commuteOffer,
            legs: $proposal->legs(),
            effectiveFrom: $proposal->effective_from->toDateString(),
            daysMask: isset($changes['daysMask']) ? (int) $changes['daysMask'] : null,
            arriveBy: $changes['arriveByLocal'] ?? null,
            leaveAt: $changes['leaveAtLocal'] ?? null,
            pickupPoints: $changes['pickupPoints'] ?? null,
            note: $proposal->note,
        );
    }

    public function leg(CommuteDirection $direction): ?CommuteOffer
    {
        return $this->legs[$direction->value] ?? null;
    }

    public function linked(): ?CommuteOffer
    {
        foreach ($this->legs as $leg) {
            if ($leg->getKey() !== $this->offer->getKey()) {
                return $leg;
            }
        }

        return null;
    }

    public function pickupLeg(): ?CommuteDirection
    {
        return $this->pickupPoints === null ? null : $this->offer->direction;
    }

    public function currentMask(CommuteOffer $leg): int
    {
        $leg->loadMissing('weekdaySchedules');

        return DaysMask::fromBitList($leg->weekdaySchedules->pluck('weekday_bit')->map(fn ($bit): int => (int) $bit)->all())->value;
    }

    public function newMask(CommuteOffer $leg): int
    {
        return $this->daysMask ?? $this->currentMask($leg);
    }

    public function shiftSeconds(CommuteOffer $leg, int $bit): int
    {
        $row = $this->row($leg, $bit);

        if ($leg->isReturn()) {
            $old = $row?->promised_departure_time ?? $row?->departure_time;

            return $this->leaveAt === null || $old === null ? 0 : self::seconds($this->leaveAt) - self::seconds((string) $old);
        }

        return $this->arriveBy === null || $row?->promised_arrival_time === null
            ? 0
            : self::seconds($this->arriveBy) - self::seconds((string) $row->promised_arrival_time);
    }

    public function changedMask(CommuteOffer $leg): int
    {
        $current = $this->currentMask($leg);
        $changed = $current & ~$this->newMask($leg);

        foreach (DaysMask::fromBits($current)->bits() as $bit) {
            if ($this->shiftSeconds($leg, $bit) !== 0) {
                $changed |= $bit;
            }
        }

        if ($this->pickupLeg() === $leg->direction && $this->pickupsDiffer($leg)) {
            $changed |= $current;
        }

        return $changed;
    }

    public function changesAnything(): bool
    {
        foreach ($this->legs as $leg) {
            if ($this->changedMask($leg) !== 0 || $this->newMask($leg) !== $this->currentMask($leg)) {
                return true;
            }
        }

        return false;
    }

    public function row(CommuteOffer $leg, int $bit): ?CommuteWeekdaySchedule
    {
        $leg->loadMissing('weekdaySchedules');

        return $leg->weekdaySchedules->firstWhere('weekday_bit', $bit);
    }

    /**
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        return array_filter([
            'daysMask' => $this->daysMask,
            'arriveByLocal' => $this->arriveBy,
            'leaveAtLocal' => $this->leaveAt,
            'pickupPoints' => $this->pickupPoints,
        ], fn ($value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public function previous(): array
    {
        $going = $this->leg(CommuteDirection::Going);
        $return = $this->leg(CommuteDirection::Return);
        $going?->loadMissing('weekdaySchedules');
        $return?->loadMissing('weekdaySchedules');

        return [
            'daysMask' => $this->currentMask($this->offer),
            'arriveByLocal' => $going?->weekdaySchedules->min('promised_arrival_time'),
            'leaveAtLocal' => $return === null ? null : ($return->weekdaySchedules->min('promised_departure_time') ?? $return->weekdaySchedules->min('departure_time')),
            'pickupPoints' => $this->pickupPoints === null ? null : $this->currentPickups($this->offer),
        ];
    }

    /**
     * @return list<array{lat: float, lng: float, address: string|null}>
     */
    public function currentPickups(CommuteOffer $leg): array
    {
        $leg->loadMissing('locations');

        $points = [];

        foreach ($leg->locations->where('type', CommuteLocationType::Pickup)->sortBy('sequence') as $pickup) {
            $points[] = ['lat' => (float) $pickup->lat, 'lng' => (float) $pickup->lng, 'address' => $pickup->address];
        }

        return $points;
    }

    private function pickupsDiffer(CommuteOffer $leg): bool
    {
        $now = array_map(fn (array $point): string => round($point['lat'], 5).','.round($point['lng'], 5), $this->currentPickups($leg));
        $new = array_map(fn (array $point): string => round((float) $point['lat'], 5).','.round((float) $point['lng'], 5), $this->pickupPoints ?? []);

        return $now !== $new;
    }

    public static function seconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time));

        return ($parts[0] ?? 0) * 3600 + ($parts[1] ?? 0) * 60 + ($parts[2] ?? 0);
    }

    private static function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        return strlen($value) === 5 ? $value.':00' : $value;
    }
}
