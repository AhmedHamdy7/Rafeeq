<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Actions\AcceptSeatOfferAction;
use App\Domains\Booking\Actions\OfferSeatsToWaitlistMembersAction;
use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Who on a waiting list can be offered which day — asked from both directions.
 *
 * 🔴 This exists because the question is now asked twice, and the two answers must not drift.
 *
 *   - a seat frees on one day, so **who is waiting for it?** ({@see OfferSeatToWaitlistAction})
 *   - the driver picks one waiting person on resume, so **which days can she be offered?**
 *     ({@see OfferSeatsToWaitlistMembersAction})
 *
 * Written as two queries over one predicate rather than two independent `where` chains. A rule that
 * lived in both places would eventually accept somebody from one direction and refuse her from the
 * other, and the symptom would be a passenger who can see an offer she cannot take.
 *
 * The predicate, in words: she is still waiting, the day is one she asked for, she has not declared
 * herself out for that day, she needs no more seats than are free, and nobody has answered her with
 * a deadline that has passed.
 *
 * @see StandbyAvailability for the "available today" half, and why it is stored as a date
 */
final class WaitlistEligibility
{
    /**
     * @return Builder<SeatRequest>
     */
    public static function requestsForTrip(ScheduledTrip $trip, int $seatsFree): Builder
    {
        $date = $trip->trip_date->toDateString();

        return SeatRequest::query()
            ->select('seat_requests.*')
            ->join('waitlist_entries', fn (JoinClause $join) => $join
                ->on('waitlist_entries.seat_request_id', '=', 'seat_requests.id')
                ->where('waitlist_entries.commute_offer_id', $trip->commute_offer_id)
                ->where('waitlist_entries.weekday', Weekday::of($trip->trip_date)->value))
            ->where('seat_requests.commute_offer_id', $trip->commute_offer_id)
            ->whereIn('seat_requests.status', self::liveStatuses())
            ->where(fn (Builder $q) => $q
                ->whereNull('seat_requests.scheduled_trip_id')
                ->orWhere('seat_requests.scheduled_trip_id', $trip->getKey()))
            ->where('seat_requests.seats', '<=', $seatsFree)
            ->where(fn (Builder $q) => $q
                ->whereNull('seat_requests.unavailable_on')
                ->orWhere('seat_requests.unavailable_on', '!=', $date))
            ->where(fn (Builder $q) => $q
                ->whereNull('seat_requests.paused_at')
                ->orWhere(fn (Builder $q) => $q
                    ->whereNotNull('seat_requests.paused_until')
                    ->where('seat_requests.paused_until', '<', $date)))
            ->where(fn (Builder $q) => $q
                ->whereNull('seat_requests.expires_at')
                ->orWhere('seat_requests.expires_at', '>', now()))
            ->whereNotExists(fn ($booked) => $booked->selectRaw('1')
                ->from('bookings')
                ->whereColumn('bookings.passenger_user_id', 'seat_requests.passenger_user_id')
                ->where('bookings.scheduled_trip_id', $trip->getKey())
                ->where('bookings.status', BookingStatus::Confirmed->value))
            ->orderBy('waitlist_entries.joined_at')
            ->orderBy('seat_requests.id');
    }

    public static function isWaitingFor(SeatRequest $request, ScheduledTrip $trip): bool
    {
        if (! self::isForDay($request, $trip)) {
            return false;
        }

        $date = $trip->trip_date->toDateString();

        if ($request->unavailable_on?->toDateString() === $date) {
            return false;
        }

        if ($request->paused_at !== null
            && ($request->paused_until === null || $request->paused_until->toDateString() >= $date)) {
            return false;
        }

        return $request->expires_at === null || $request->expires_at->isFuture();
    }

    public static function isForDay(SeatRequest $request, ScheduledTrip $trip): bool
    {
        if ($request->commute_offer_id !== $trip->commute_offer_id
            || ! in_array($request->status, WaitingList::LIVE_STATUSES, true)) {
            return false;
        }

        if ($request->scheduled_trip_id !== null && $request->scheduled_trip_id !== $trip->getKey()) {
            return false;
        }

        return in_array(Weekday::of($trip->trip_date), WaitingList::weekdays($request), true);
    }

    /**
     * The days this one waiting person could be offered, soonest first.
     *
     * Only days that have not started and still have room. A commute that resumes on Wednesday has
     * Monday and Tuesday in its past; offering those would be offering a lift that has already not
     * happened.
     *
     * 🔴 `seats_taken + seats <= seats_total` is checked here so the driver is not shown an offer
     * that cannot be honoured — but it is NOT what makes the allocation safe. That happens under
     * the trip's row lock when somebody accepts ({@see AcceptSeatOfferAction}),
     * because between this query and her tap the seat can go to anybody.
     *
     * @return Builder<ScheduledTrip>
     */
    public static function tripsForRequest(SeatRequest $request): Builder
    {
        return ScheduledTrip::query()
            ->where('commute_offer_id', $request->commute_offer_id)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->whereRaw('seats_taken + ? <= seats_total', [$request->seats])
            ->when(
                $request->scheduled_trip_id !== null,
                // A trial asked for one specific day and wants no other.
                fn (Builder $q) => $q->whereKey($request->scheduled_trip_id),
            )
            /*
             * 🔴 And not the day she said she could not ride (v5 §8), which matters here as well as
             * in the fan-out: resuming a paused commute offers seats "automatically to available
             * members", and the driver choosing from her waiting list must not be handed a day the
             * member has already declared herself out of. Same rule, asked from the other side —
             * which is the whole reason both questions live in this one class.
             */
            ->when(
                $request->unavailable_on !== null,
                fn (Builder $q) => $q->where('trip_date', '!=', $request->unavailable_on->toDateString()),
            )
            // R-7: none of the days she has paused, and nothing at all for an open-ended pause.
            ->when(
                $request->paused_at !== null,
                fn (Builder $q) => $request->paused_until === null
                    ? $q->whereRaw('1 = 0')
                    : $q->where('trip_date', '>', $request->paused_until->toDateString()),
            )
            ->orderBy('departure_at')
            // Standard #42: a tiebreak, so two days departing at the same minute order the same way
            // every time this runs.
            ->orderBy('id');
    }

    /**
     * @return list<string>
     */
    private static function liveStatuses(): array
    {
        return array_map(fn (SeatRequestStatus $status): string => $status->value, WaitingList::LIVE_STATUSES);
    }
}
