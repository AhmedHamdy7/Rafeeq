<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Card\Support\CardChanges;
use Illuminate\Support\Facades\DB;

final readonly class WidenSeatOffersAction
{
    public function __construct(private OfferSeatToWaitlistAction $offerSeat) {}

    public function due(): int
    {
        $widened = 0;

        SeatOffer::query()
            ->whereNotNull('head_start_until')
            ->whereNull('widened_at')
            ->where('head_start_until', '<=', now())
            ->orderBy('id')
            ->pluck('id')
            ->each(function (string $id) use (&$widened): void {
                $widened += $this->widen($id) ? 1 : 0;
            });

        return $widened;
    }

    public function widen(string $offerId): bool
    {
        return DB::transaction(function () use ($offerId): bool {
            $offer = SeatOffer::query()->whereKey($offerId)->lockForUpdate()->first();

            if ($offer === null || ! $offer->hasHeadStart()) {
                return false;
            }

            $changes = new CardChanges;

            $this->offerSeat->widen($offer, $changes);

            $changes->flush();

            return true;
        });
    }
}
