<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Actions\DisplaceConfirmedBookingsAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Outbox\Contracts\AppliesEffect;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Reliability\Enums\ReliabilityEventCause;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\ReliabilityLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class FinishCommuteDeletionAction implements AppliesEffect
{
    public const string RULE = 'D-29';

    public function __construct(private ChangeCommuteStatusAction $status) {}

    /**
     * @param  Collection<string, Collection<int, Booking>>  $riders
     */
    private function tellRiders(CommuteOffer $offer, Collection $riders, string $deletionId): void
    {
        $offer->loadMissing('driverProfile.user');

        foreach ($riders as $userId => $bookings) {
            $first = $bookings->sortBy(fn (Booking $booking) => $booking->scheduledTrip->departure_at)->first();

            if ($first?->passenger === null) {
                continue;
            }

            Notifier::send($first->passenger, NotificationType::CommuteDeletedSeatCancelled, params: [
                'name' => (string) ($offer->driverProfile?->user?->public_first_name ?? ''),
                'days' => $bookings->count(),
            ], data: [
                'commuteId' => (string) $offer->getKey(),
                'bookingId' => (string) $first->getKey(),
                'fromDate' => $first->scheduledTrip->trip_date->toDateString(),
            ], dedupeKey: "commute_deleted:{$deletionId}:{$userId}");
        }
    }

    public function apply(array $payload): void
    {
        DB::transaction(fn () => CardChanges::batch(function () use ($payload): void {
            $offers = CommuteOffer::query()
                ->whereKey($payload['commuteIds'] ?? [])
                ->where('status', CommuteOfferStatus::Archived->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($offers->isEmpty()) {
                return;
            }

            $nextBookings = ($payload['nextTripId'] ?? null) === null ? collect() : Booking::query()
                ->where('scheduled_trip_id', $payload['nextTripId'])
                ->where('status', BookingStatus::Confirmed->value)
                ->with('scheduledTrip')
                ->orderBy('id')
                ->get();

            $riders = $offers->flatMap(fn (CommuteOffer $offer) => DisplaceConfirmedBookingsAction::futureConfirmedBookings($offer))->groupBy('passenger_user_id');

            foreach ($offers as $offer) {
                $this->status->retire($offer, tell: false);
            }

            $this->tellRiders($offers->first(), $riders, (string) $payload['deletionId']);

            $percent = (int) ($payload['feePercent'] ?? 0);
            $charged = 0;

            foreach ($nextBookings as $booking) {
                $charged += DriverFees::charge($booking, DriverFees::DELETE, $percent, self::RULE, (string) $payload['deletionId']) === null ? 0 : 1;
            }

            if ($charged > 0) {
                ReliabilityLedger::record(
                    (string) $offers->first()->driver_profile_id,
                    ReliabilityEventKind::DriverCancelledBooking,
                    booking: $nextBookings->first(),
                    commuteOfferId: (string) $offers->first()->getKey(),
                    cause: ReliabilityEventCause::CommuteDeleted,
                );
            }
        }));
    }
}
