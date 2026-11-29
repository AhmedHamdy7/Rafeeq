<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use Illuminate\Support\Collection;

final readonly class TripPair
{
    public function __construct(public ?CommuteOffer $going, public ?CommuteOffer $return) {}

    public static function of(CommuteOffer $offer): self
    {
        if ($offer->direction === CommuteDirection::Return) {
            $going = $offer->return_of_commute_id === null ? null : CommuteOffer::query()
                ->whereKey($offer->return_of_commute_id)
                ->whereNot('status', CommuteOfferStatus::Archived->value)
                ->first();

            return new self($going, $offer);
        }

        $return = CommuteOffer::query()
            ->where('return_of_commute_id', $offer->getKey())
            ->whereNot('status', CommuteOfferStatus::Archived->value)
            ->orderBy('id')
            ->first();

        return new self($offer, $return);
    }

    /**
     * @return Collection<int, CommuteOffer>
     */
    public function offers(): Collection
    {
        return collect([$this->going, $this->return])->filter()->values();
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->offers()->map(fn (CommuteOffer $offer): string => (string) $offer->getKey())->all();
    }

    public function leg(string $commuteOfferId): string
    {
        return $this->return !== null && (string) $this->return->getKey() === $commuteOfferId ? 'return' : 'going';
    }

    public function forLeg(string $leg): ?CommuteOffer
    {
        return $leg === 'return' ? $this->return : $this->going;
    }

    /**
     * @return list<string>
     */
    public function legs(): array
    {
        return array_values(array_filter([
            $this->going === null ? null : 'going',
            $this->return === null ? null : 'return',
        ]));
    }
}
