<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

final readonly class WithdrawSeatOfferAction
{
    public function __construct(private OfferSeatToWaitlistAction $offerSeat) {}

    public function execute(SeatOffer $offer): SeatOffer
    {
        return DB::transaction(function () use ($offer): SeatOffer {
            $offer = SeatOffer::query()->whereKey($offer->getKey())->lockForUpdate()->with('seatRequest')->firstOrFail();

            if (! $offer->status->isLive()) {
                throw DomainException::of(ErrorCode::SeatOfferClosed, fields: [
                    'status' => [$offer->status->value],
                ]);
            }

            SeatOfferClosure::close($offer, SeatOfferStatus::Withdrawn, SeatOfferClosedReason::WithdrawnByDriver);

            $changes = CardChanges::of(
                (string) SeatRequest::query()->whereKey($offer->seat_request_id)->value('passenger_user_id'),
                CardKind::SeatOffer,
                (string) $offer->getKey(),
            );

            $this->offerSeat->widen($offer, $changes);

            $changes->flush();

            return $offer;
        });
    }
}
