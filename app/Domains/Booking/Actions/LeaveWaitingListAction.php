<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

final readonly class LeaveWaitingListAction
{
    public function execute(SeatRequest $request, Weekday $weekday): SeatRequest
    {
        return DB::transaction(function () use ($request, $weekday): SeatRequest {
            $request = SeatRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($weekday, WaitingList::weekdays($request), true)
                || ! in_array($request->status, WaitingList::LIVE_STATUSES, true)) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            WaitingList::leave($request, [$weekday]);

            $changes = CardChanges::of((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->getKey());

            $offers = SeatOffer::query()
                ->where('seat_request_id', $request->getKey())
                ->open()
                ->whereHas('scheduledTrip', fn ($trip) => $trip->whereRaw('DAYOFWEEK(trip_date) = ?', [$weekday->sqlDayOfWeek()]))
                ->with('seatRequest')
                ->get();

            foreach ($offers as $offer) {
                SeatOfferClosure::close($offer, SeatOfferStatus::Closed, SeatOfferClosedReason::RequestWithdrawn);
                $changes->add((string) $request->passenger_user_id, CardKind::SeatOffer, (string) $offer->getKey());
            }

            if ($request->status === SeatRequestStatus::Waitlisted && WaitingList::weekdays($request) === []) {
                $request->forceFill([
                    'status' => SeatRequestStatus::Withdrawn->value,
                    'responded_at' => now(),
                ])->save();
            }

            $changes->add(
                (string) CommuteOffer::query()->whereKey($request->commute_offer_id)->value('driver_profile_id'),
                CardKind::SeatRequest,
                (string) $request->getKey(),
            )->flush();

            return $request;
        });
    }
}
