<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Actions\DisplaceConfirmedBookingsAction;
use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\PausedRider;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Commute\Support\TripPair;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Support\DriverCommission;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Reliability\Enums\ReliabilityEventCause;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ResumeCommuteAction
{
    public function __construct(
        private ChangeCommuteStatusAction $status,
        private GenerateScheduledTripsAction $generateTrips,
        private OfferSeatToWaitlistAction $offerSeat,
    ) {}

    public static function handles(CommuteOffer $offer): bool
    {
        return $offer->operation === CommuteOperation::Paused
            || ($offer->intake === CommuteIntake::PausedForPause && $offer->operation === CommuteOperation::Running);
    }

    public function execute(CommuteOffer $offer): CommuteOffer
    {
        if ($offer->operation === CommuteOperation::Paused) {
            return $this->afterPause(TripPair::of($offer), $offer);
        }

        if ($offer->intake === CommuteIntake::PausedForPause) {
            return $this->cancelPause(TripPair::of($offer), $offer, notify: true);
        }

        return $this->status->resume($offer);
    }

    /**
     * Undo of a pause just set (D-29): the same as cancelling it, but nobody had been told yet, so
     * nobody is told now.
     */
    public function undoPause(CommuteOffer $offer): CommuteOffer
    {
        return $this->cancelPause(TripPair::of($offer), $offer, notify: false);
    }

    private function cancelPause(TripPair $pair, CommuteOffer $offer, bool $notify): CommuteOffer
    {
        return DB::transaction(function () use ($pair, $offer, $notify): CommuteOffer {
            $offers = CommuteOffer::query()->whereKey($pair->ids())->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (CommuteOffer $one): bool => $one->intake === CommuteIntake::PausedForPause && $one->operation === CommuteOperation::Running);

            $changes = CardChanges::of((string) $offer->driver_profile_id, CardKind::Drive, (string) $offer->getKey());
            $told = [];

            foreach ($offers as $one) {
                $from = $one->paused_from?->toDateString();
                $pausedAt = $one->paused_at;

                foreach (DisplaceConfirmedBookingsAction::futureConfirmedBookings($one) as $booking) {
                    if ($from !== null) {
                        DriverFees::void($booking, DriverFees::PAUSE, 'pause_cancelled', SchedulePauseAction::instance($one, $from));
                    }

                    $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey());

                    if ($from !== null && $booking->scheduledTrip->trip_date->toDateString() >= $from && $booking->passenger !== null) {
                        $told[(string) $booking->passenger_user_id] = $booking->passenger;
                    }
                }

                ReliabilityEvent::query()
                    ->where('commute_offer_id', $one->getKey())
                    ->where('cause', ReliabilityEventCause::Pause->value)
                    ->whereNull('reversed_at')
                    ->when($pausedAt !== null, fn ($query) => $query->where('occurred_at', '>=', $pausedAt))
                    ->update(['reversed_at' => now()]);

                $one->forceFill([
                    'intake' => CommuteIntake::Open->value,
                    'paused_from' => null,
                    'paused_at' => null,
                    'pause_fee_piastres' => 0,
                ])->save();
            }

            $offer->loadMissing('driverProfile.user');

            foreach ($notify ? $told : [] as $userId => $passenger) {
                Notifier::send($passenger, NotificationType::CommutePauseCancelled, params: [
                    'name' => (string) ($offer->driverProfile?->user?->public_first_name ?? ''),
                ], data: ['commuteId' => (string) $offer->getKey()], dedupeKey: "commute_pause_cancelled:{$offer->getKey()}:{$userId}:".now()->timestamp);
            }

            $changes->flush();

            return $offer->refresh();
        });
    }

    private function afterPause(TripPair $pair, CommuteOffer $offer): CommuteOffer
    {
        $paused = $pair->offers()->filter(fn (CommuteOffer $one): bool => $one->operation === CommuteOperation::Paused)->values();

        foreach ($paused as $one) {
            CreateCommuteOfferAction::assertDriverMayPublish($one->driverProfile);
            CommuteGuards::assertDriverMayUseAudience((string) $one->driver_profile_id, $one->audience);
            DriverCommission::assertNotOverdue($one->driver_profile_id);
            $vehicle = CreateCommuteOfferAction::usableVehicle($one->driverProfile, $one->vehicle_id);
            CreateCommuteOfferAction::assertCommuteFitsVehicle($one, $vehicle);
            CommuteGuards::assertNoOverlap($one);
        }

        return DB::transaction(function () use ($paused, $offer): CommuteOffer {
            $offered = [];

            foreach ($paused as $one) {
                ChangeCommuteStatusAction::assertOperationCanBecome($one, CommuteOperation::Running);

                $one->forceFill([
                    'operation' => CommuteOperation::Running->value,
                    'operation_reason' => null,
                    'intake' => CommuteIntake::Open->value,
                    'paused_at' => null,
                    'paused_from' => null,
                    'paused_message' => null,
                    'pause_fee_piastres' => 0,
                ])->save();

                $this->generateTrips->execute($one->refresh());

                foreach ($this->offerSeatsBack($one) as $userId => $fromDate) {
                    $offered[$userId] = min($offered[$userId] ?? $fromDate, $fromDate);
                }
            }

            $offer->loadMissing('driverProfile.user');
            $riders = PausedRider::query()->whereIn('passenger_user_id', array_keys($offered))->with('passenger')->get()->keyBy('passenger_user_id');

            foreach ($offered as $userId => $fromDate) {
                $passenger = $riders->get($userId)?->passenger;

                if ($passenger === null) {
                    continue;
                }

                Notifier::send($passenger, NotificationType::CommuteResumedSeatBack, params: [
                    'name' => (string) ($offer->driverProfile?->user?->public_first_name ?? ''),
                    'date' => CarbonImmutable::parse($fromDate)->format('j/n'),
                ], data: [
                    'commuteId' => (string) $offer->getKey(),
                    'fromDate' => $fromDate,
                ], dedupeKey: "commute_resumed_seat_back:{$offer->getKey()}:{$userId}:".now()->timestamp);
            }

            CardChanges::of((string) $offer->driver_profile_id, CardKind::Drive, (string) $offer->getKey())->flush();

            return $offer->refresh();
        });
    }

    /**
     * @return array<string, string>
     */
    private function offerSeatsBack(CommuteOffer $offer): array
    {
        $riders = PausedRider::query()
            ->where('commute_offer_id', $offer->getKey())
            ->whereNull('offered_at')
            ->with('seatRequest')
            ->orderBy('id')
            ->get();

        $offered = [];

        foreach ($riders as $rider) {
            $request = $rider->seatRequest;
            $rider->forceFill(['offered_at' => now()])->save();

            if ($request === null || ! in_array($request->status, [SeatRequestStatus::Approved, SeatRequestStatus::Waitlisted], true)) {
                continue;
            }

            $weekdays = Weekday::inMask($rider->weekdays_mask);
            WaitingList::join($request, $weekdays);
            $request->load('waitlistEntries');

            foreach ($weekdays as $weekday) {
                $trips = $this->upcomingOn($offer, $weekday);

                if ($trips->isEmpty()) {
                    continue;
                }

                $this->offerSeat->forWeekday($trips, SeatOfferScope::EveryWeekday, max(1, (int) $request->seats), $request, source: SeatOfferSource::DriverResume);

                $date = $trips->first()->trip_date->toDateString();
                $offered[(string) $rider->passenger_user_id] = min($offered[(string) $rider->passenger_user_id] ?? $date, $date);
            }
        }

        return $offered;
    }

    /**
     * @return Collection<int, ScheduledTrip>
     */
    private function upcomingOn(CommuteOffer $offer, Weekday $weekday): Collection
    {
        return ScheduledTrip::query()
            ->where('commute_offer_id', $offer->getKey())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->orderBy('trip_date')
            ->get()
            ->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $weekday)
            ->values();
    }
}
