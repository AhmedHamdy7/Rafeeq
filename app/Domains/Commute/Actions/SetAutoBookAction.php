<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Models\CommuteOffer;

final readonly class SetAutoBookAction
{
    public function execute(CommuteOffer $offer, bool $enabled): CommuteOffer
    {
        $offer->forceFill([
            'auto_book_enabled' => $enabled,
            'auto_book_answered_at' => now(),
        ])->save();

        return $offer;
    }
}
