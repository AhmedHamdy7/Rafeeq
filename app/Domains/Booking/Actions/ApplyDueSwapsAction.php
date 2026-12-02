<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\BookingActorType;
use App\Domains\Booking\Enums\BookingEventType;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\CommuteSwapStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\CommuteSwap;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Booking\Support\BookingEventLog;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use Illuminate\Support\Facades\DB;

final readonly class ApplyDueSwapsAction
{
    public function __construct(
        private OfferSeatToWaitlistAction $offerSeat,
        private BuildNavigationItineraryAction $itinerary,
    ) {}

    public function due(): int
    {
        $applied = 0;

        CommuteSwap::query()
            ->where('status', CommuteSwapStatus::Scheduled->value)
            ->where('applies_at', '<=', now())
            ->orderBy('applies_at')
            ->orderBy('id')
            ->pluck('id')
            ->each(function (string $id) use (&$applied): void {
                $applied += $this->apply($id) ? 1 : 0;
            });

        return $applied;
    }

    public function apply(string $swapId): bool
    {
        return DB::transaction(function () use ($swapId): bool {
            $swap = CommuteSwap::query()->whereKey($swapId)->lockForUpdate()->first();

            if ($swap === null || $swap->status !== CommuteSwapStatus::Scheduled) {
                return false;
            }

            $bookings = Booking::query()
                ->where('passenger_user_id', $swap->out_user_id)
                ->where('status', BookingStatus::Confirmed->value)
                ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                    ->where('commute_offer_id', $swap->commute_offer_id)
                    ->where('status', ScheduledTripStatus::Scheduled->value)
                    ->where('departure_at', '>', now())
                    ->when(
                        $swap->scope === SeatOfferScope::OneDate,
                        fn ($trips) => $trips->where('trip_date', $swap->date->toDateString()),
                        fn ($trips) => $trips->where('trip_date', '>=', $swap->date->toDateString()),
                    )
                    ->select('id'))
                ->orderBy('scheduled_trip_id')
                ->get();

            $trips = ScheduledTrip::query()
                ->whereIn('id', $bookings->pluck('scheduled_trip_id')->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $swap->weekday)
                ->keyBy('id');

            $bookings = Booking::query()
                ->whereKey($bookings->modelKeys())
                ->where('status', BookingStatus::Confirmed->value)
                ->orderBy('scheduled_trip_id')
                ->lockForUpdate()
                ->get();

            $changes = new CardChanges;
            $seats = 1;

            foreach ($bookings as $booking) {
                $trip = $trips->get($booking->scheduled_trip_id);

                if ($trip === null) {
                    continue;
                }

                $booking->forceFill([
                    'status' => BookingStatus::RemovedBySwap->value,
                    'cancelled_at' => now(),
                    'cancelled_reason' => CancelCode::SwappedOut->value,
                    'cancel_code' => CancelCode::SwappedOut->value,
                    'cancellation_fee_piastres' => 0,
                    'owed_rides_piastres' => 0,
                ])->save();

                $seats = max($seats, (int) $booking->seats_reserved);
                $trip->decrement('seats_taken', min((int) $booking->seats_reserved, (int) $trip->seats_taken));
                $this->itinerary->bump($trip->getKey());

                BookingEventLog::record(
                    $booking,
                    BookingEventType::Cancelled,
                    BookingActorType::Driver,
                    $swap->created_by,
                    from: BookingStatus::Confirmed,
                    metadata: ['swap_id' => (string) $swap->getKey()],
                );

                $changes->add((string) $swap->out_user_id, CardKind::Booking, (string) $booking->getKey())
                    ->add((string) $booking->driver_profile_id, CardKind::Booking, (string) $booking->getKey());
            }

            if ($bookings->isNotEmpty()) {
                OwedRides::refreshIfOwing((string) $swap->out_user_id, (string) $bookings->first()->driver_profile_id);
            }

            $this->stopTheOutRider($swap);

            $freed = $trips->filter(fn (ScheduledTrip $trip): bool => $bookings->contains('scheduled_trip_id', $trip->getKey()))
                ->map(fn (ScheduledTrip $trip): ScheduledTrip => $trip->refresh())
                ->sortBy('trip_date')
                ->values();

            $release = $freed->isEmpty() ? null : $this->offerSeat->forWeekday(
                $freed,
                $swap->scope,
                $seats,
                SeatRequest::query()->whereKey($swap->in_seat_request_id)->with('waitlistEntries')->first(),
            );

            $swap->forceFill([
                'status' => CommuteSwapStatus::Applied->value,
                'applied_at' => now(),
                'release_event_id' => $release,
            ])->save();

            $changes->flush();

            return true;
        });
    }

    private function stopTheOutRider(CommuteSwap $swap): void
    {
        WaitlistEntry::query()
            ->where('commute_offer_id', $swap->commute_offer_id)
            ->where('weekday', $swap->weekday->value)
            ->whereIn('seat_request_id', SeatRequest::query()
                ->where('passenger_user_id', $swap->out_user_id)
                ->where('commute_offer_id', $swap->commute_offer_id)
                ->select('id'))
            ->delete();

        if ($swap->scope !== SeatOfferScope::EveryWeekday) {
            return;
        }

        $member = GroupMember::query()->whereKey($swap->out_membership_id)->lockForUpdate()->first();

        if ($member !== null && $member->committed_days_mask !== null) {
            $member->forceFill(['committed_days_mask' => $member->committed_days_mask & ~$swap->weekday->bit()])->save();
        }
    }
}
