<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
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
 *     (the driver's own offers)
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
     * @return list<string>
     */
    private static function liveStatuses(): array
    {
        return array_map(fn (SeatRequestStatus $status): string => $status->value, WaitingList::LIVE_STATUSES);
    }
}
