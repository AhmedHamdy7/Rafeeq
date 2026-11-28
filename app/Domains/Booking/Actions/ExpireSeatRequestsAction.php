<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\RideAlternatives;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ExpireSeatRequestsAction
{
    private const int BATCH = 500;

    public function execute(?string $onlyId = null): int
    {
        $total = 0;

        do {
            $expired = DB::transaction(fn (): int => $this->batch($onlyId));
            $total += $expired;
        } while ($expired === self::BATCH && $onlyId === null);

        return $total;
    }

    private function batch(?string $onlyId): int
    {
        $due = SeatRequest::query()
            ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Counteroffered->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->when($onlyId !== null, fn ($query) => $query->whereKey($onlyId))
            ->orderBy('expires_at')
            ->limit(self::BATCH)
            ->lock('for update skip locked')
            ->get();

        if ($due->isEmpty()) {
            return 0;
        }

        $due->load(['passenger', 'commuteOffer.driverProfile.user', 'scheduledTrip', 'commuteOffer.scheduledTrips' => fn ($query) => $query
            ->where('departure_at', '>', now())
            ->orderBy('departure_at')
            ->limit(20)]);

        $changes = new CardChanges;
        $told = [];

        foreach ($due as $request) {
            if (! $request->status->canTransitionTo(SeatRequestStatus::Expired)) {
                continue;
            }

            $request->status = SeatRequestStatus::Expired->value;
            $request->save();

            $legs = $this->otherLegs($request);

            foreach ($legs as $leg) {
                $leg->status = $leg->status->canTransitionTo(SeatRequestStatus::Expired) ? SeatRequestStatus::Expired->value : SeatRequestStatus::Ended->value;
                $leg->save();
                $this->addCards($changes, $leg);
            }

            $this->addCards($changes, $request);

            $key = $request->request_group_id ?? $request->id;

            if (isset($told[$key])) {
                continue;
            }

            $told[$key] = true;

            $driver = $request->commuteOffer?->driverProfile?->user;
            $alternatives = RideAlternatives::for($request, $request->scheduledTrip ?? $request->commuteOffer?->scheduledTrips->first());

            Notifier::send($request->passenger, NotificationType::SeatRequestExpired,
                ['name' => (string) $driver?->public_first_name],
                [
                    'seatRequestId' => (string) $request->id,
                    'requestGroupId' => $request->request_group_id,
                    'answerBy' => $request->expires_at?->toIso8601String(),
                    'alternativesCount' => $alternatives['count'],
                    'alternativesAroundLocal' => $alternatives['aroundLocal'],
                ],
                dedupeKey: "seat_request_expired:{$key}",
            );
        }

        $changes->flush();

        return $due->count();
    }

    /**
     * @return Collection<int, SeatRequest>
     */
    private function otherLegs(SeatRequest $request): Collection
    {
        if ($request->request_group_id === null) {
            return new Collection;
        }

        return SeatRequest::query()
            ->where('request_group_id', $request->request_group_id)
            ->whereKeyNot($request->id)
            ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Counteroffered->value, SeatRequestStatus::Waitlisted->value])
            ->lockForUpdate()
            ->get();
    }

    private function addCards(CardChanges $changes, SeatRequest $request): void
    {
        $changes->add((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->id);

        $driverId = $request->relationLoaded('commuteOffer')
            ? $request->commuteOffer?->driver_profile_id
            : $request->commuteOffer()->value('driver_profile_id');

        $changes->add((string) $driverId, CardKind::SeatRequest, (string) $request->id);
    }
}
