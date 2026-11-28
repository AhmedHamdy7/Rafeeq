<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Illuminate\Support\Facades\DB;

final readonly class RemoveFromWaitingListAction
{
    /**
     * @return array{0: SeatRequest, 1: UndoToken}
     */
    public function execute(SeatRequest $request, User $driver): array
    {
        return DB::transaction(fn (): array => Undo::run($driver, UndoableAction::WaitlistRemove, function () use ($request, $driver): array {
            $request = SeatRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            $entries = WaitlistEntry::query()->where('seat_request_id', $request->getKey())->get();

            if ($entries->isEmpty() || ! in_array($request->status, WaitingList::LIVE_STATUSES, true)) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            $offers = SeatOffer::query()
                ->where('seat_request_id', $request->getKey())
                ->open()
                ->with('seatRequest')
                ->get();

            $previous = [
                'seatRequestId' => (string) $request->getKey(),
                'previousStatus' => $request->status->value,
                'previousRespondedAt' => $request->responded_at?->toIso8601String(),
                'entries' => $entries->map(fn (WaitlistEntry $entry): array => [
                    'weekday' => $entry->weekday->value,
                    'joinedAt' => $entry->joined_at->toIso8601String(),
                ])->values()->all(),
                'offerIds' => $offers->modelKeys(),
            ];

            WaitingList::leave($request);

            $changes = CardChanges::of((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->getKey())
                ->add((string) $driver->id, CardKind::SeatRequest, (string) $request->getKey());

            foreach ($offers as $offer) {
                SeatOfferClosure::close($offer, SeatOfferStatus::Withdrawn, SeatOfferClosedReason::WithdrawnByDriver);
                $changes->add((string) $request->passenger_user_id, CardKind::SeatOffer, (string) $offer->getKey());
            }

            if ($request->status === SeatRequestStatus::Waitlisted) {
                $request->forceFill([
                    'status' => SeatRequestStatus::Rejected->value,
                    'responded_by' => $driver->id,
                    'responded_at' => now(),
                ])->save();
            }

            $request->loadMissing('passenger');

            if ($request->passenger !== null) {
                Notifier::send($request->passenger, NotificationType::RemovedFromWaitlist,
                    ['name' => $driver->public_first_name],
                    ['seatRequestId' => (string) $request->getKey(), 'commuteId' => (string) $request->commute_offer_id],
                    dedupeKey: "removed_from_waitlist:{$request->getKey()}:".now()->getTimestamp(),
                );
            }

            $changes->flush();

            return [$request, $previous];
        }));
    }
}
