<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatMoveStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatMove;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Support\SeatPlan;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Facades\DB;

final readonly class SeatMoveAction
{
    public function __construct(private CreateBookingAction $createBooking) {}

    public function move(SeatRequest $request, CommuteOffer $offer, Weekday $from, Weekday $to, Vehicle $vehicle, ?Vehicle $previous): SeatMove
    {
        $trips = SeatPlan::futureTrips($offer);
        $released = $this->release($request, $trips->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $from), 'seat_moved');
        $booked = $this->book($request, $offer, $trips->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $to));
        $this->swapDays($request, $offer, $from, $to);

        $move = SeatMove::query()->create([
            'seat_request_id' => $request->id,
            'commute_offer_id' => $offer->id,
            'vehicle_id' => $vehicle->id,
            'previous_vehicle_id' => $previous?->id,
            'from_weekday' => $from,
            'to_weekday' => $to,
            'booking_ids' => array_map(fn (Booking $booking): string => (string) $booking->id, $booked),
            'status' => SeatMoveStatus::Moved,
        ]);

        $passenger = User::query()->find($request->passenger_user_id);

        if ($passenger !== null && $booked !== []) {
            Notifier::send($passenger, NotificationType::SeatMoved, params: [
                'name' => (string) ($offer->driverProfile?->user?->public_first_name ?? ''),
                'from' => __('weekdays.'.$from->value, [], $passenger->preferred_language ?: config('app.locale')),
                'to' => __('weekdays.'.$to->value, [], $passenger->preferred_language ?: config('app.locale')),
            ], data: [
                'bookingId' => (string) $booked[0]->id,
                'commuteId' => (string) $offer->id,
                'fromWeekday' => $from->value,
                'toWeekday' => $to->value,
            ], dedupeKey: "seat_moved:{$move->id}");
        }

        $this->cards($request, [...$released, ...$booked]);

        return $move;
    }

    public function decline(Booking $booking, User $passenger): SeatMove
    {
        return DB::transaction(function () use ($booking, $passenger): SeatMove {
            $move = SeatMove::query()
                ->where('seat_request_id', $booking->seat_request_id)
                ->where('status', SeatMoveStatus::Moved->value)
                ->lockForUpdate()
                ->get()
                ->first(fn (SeatMove $candidate): bool => in_array((string) $booking->id, $candidate->booking_ids ?? [], true));

            if ($move === null || (string) $booking->passenger_user_id !== (string) $passenger->id) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            $request = SeatRequest::query()->lockForUpdate()->findOrFail($move->seat_request_id);
            $offer = CommuteOffer::query()->with('driverProfile.user')->findOrFail($move->commute_offer_id);
            $trips = SeatPlan::futureTrips($offer);
            $released = $this->release($request, $trips->filter(fn (ScheduledTrip $trip): bool => in_array((string) $trip->id, Booking::query()->whereKey($move->booking_ids)->pluck('scheduled_trip_id')->all(), true)), 'seat_move_declined');
            $home = $trips->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $move->from_weekday);

            if ($home->contains(fn (ScheduledTrip $trip): bool => (int) $trip->seats_taken + (int) $request->seats > (int) $trip->seats_total)) {
                $this->keepOldCar($offer, $move, $home);
            }

            $booked = $this->book($request, $offer, $home->map(fn (ScheduledTrip $trip): ScheduledTrip => $trip->refresh()));
            $this->swapDays($request, $offer, $move->to_weekday, $move->from_weekday);

            $move->forceFill(['status' => SeatMoveStatus::Declined, 'declined_at' => now()])->save();
            $this->cards($request, [...$released, ...$booked]);

            return $move;
        });
    }

    /**
     * @param  iterable<ScheduledTrip>  $home
     */
    private function keepOldCar(CommuteOffer $offer, SeatMove $move, iterable $home): void
    {
        $previous = $move->previous_vehicle_id === null ? null : Vehicle::query()->find($move->previous_vehicle_id);

        if ($previous === null) {
            throw DomainException::of(ErrorCode::CarChangeDropsRiders, fields: ['weekday' => [$move->from_weekday->value]]);
        }

        CommuteVehicleSchedule::query()->updateOrCreate(
            ['commute_offer_id' => $offer->id, 'weekday' => $move->from_weekday->value, 'from_date' => now('Africa/Cairo')->toDateString()],
            ['vehicle_id' => $previous->id],
        );

        $seats = (int) $previous->approved_seats;

        foreach ($home as $trip) {
            $trip->forceFill(['seats_total' => max((int) $trip->seats_total, $seats)])->save();
        }
    }

    /**
     * @param  iterable<ScheduledTrip>  $trips
     * @return list<Booking>
     */
    private function release(SeatRequest $request, iterable $trips, string $reason): array
    {
        $released = [];

        foreach ($trips as $trip) {
            $booking = Booking::query()
                ->where('scheduled_trip_id', $trip->id)
                ->where('seat_request_id', $request->id)
                ->where('status', BookingStatus::Confirmed->value)
                ->first();

            if ($booking === null) {
                continue;
            }

            $booking->forceFill(['status' => BookingStatus::CancelledByDriver, 'cancelled_at' => now(), 'cancelled_reason' => $reason])->save();
            ScheduledTrip::query()->whereKey($trip->id)->where('seats_taken', '>=', (int) $booking->seats_reserved)->decrement('seats_taken', (int) $booking->seats_reserved);
            $released[] = $booking;
        }

        return $released;
    }

    /**
     * @param  iterable<ScheduledTrip>  $trips
     * @return list<Booking>
     */
    private function book(SeatRequest $request, CommuteOffer $offer, iterable $trips): array
    {
        $group = $offer->group()->first();
        $booked = [];

        foreach ($trips as $trip) {
            $trip = ScheduledTrip::query()->lockForUpdate()->findOrFail($trip->id);

            if ((int) $trip->seats_taken + (int) $request->seats > (int) $trip->seats_total) {
                throw DomainException::of(ErrorCode::CarChangeDropsRiders, fields: ['date' => [$trip->trip_date->toDateString()]]);
            }

            $booked[] = $this->createBooking->execute($request, $trip, $group);
            $trip->increment('seats_taken', (int) $request->seats);
        }

        return $booked;
    }

    private function swapDays(SeatRequest $request, CommuteOffer $offer, Weekday $from, Weekday $to): void
    {
        $mask = (int) ($request->requested_days_mask ?? 0);
        $mask = ($mask & ~$from->bit()) | $to->bit();
        $request->forceFill(['requested_days_mask' => $mask])->save();

        $group = $offer->group()->first();

        if ($group !== null) {
            GroupMember::query()
                ->where('commute_group_id', $group->id)
                ->where('user_id', $request->passenger_user_id)
                ->whereNotNull('committed_days_mask')
                ->get()
                ->each(fn (GroupMember $member) => $member->forceFill([
                    'committed_days_mask' => DaysMask::fromBits(((int) $member->committed_days_mask & ~$from->bit()) | $to->bit())->value,
                ])->save());
        }
    }

    /**
     * @param  list<Booking>  $bookings
     */
    private function cards(SeatRequest $request, array $bookings): void
    {
        $changes = CardChanges::of((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->id);

        foreach ($bookings as $booking) {
            $changes->add((string) $request->passenger_user_id, CardKind::Booking, (string) $booking->id);
        }

        $changes->flush();
    }
}
