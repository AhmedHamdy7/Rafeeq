<?php

namespace App\Domains\Matching\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\SameTimeBookings;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Collection;

/**
 * Where the person asking already stands with each day on a page of results (DISCOVER-6, -7).
 *
 * The detail screen has ONE action button, and which one depends on her: free seat → Request Seat;
 * full, or overlapping a seat she already holds (BOOK-17) → Request to Join Waiting List; already
 * asked → nothing to ask again (`BOOKING_ALREADY_REQUESTED`); already riding → her booking. The
 * server enforced all of it, and told her only after she tapped.
 *
 * Built once for a page — two queries whatever the number of cards — and read per day, because both
 * answers are per DATE: a recurring request covers some weekdays and not others, and a booking on
 * Tuesday says nothing about Wednesday.
 *
 * 🔒 Only ever about the viewer's own requests and bookings. `driverFirstName` on an overlap is the
 * driver she already rides with, whose name she was given when that booking was confirmed.
 */
final class PassengerStanding
{
    /** Requests still waiting on somebody, as `myStatus.kind`. */
    private const array OPEN_REQUESTS = [
        SeatRequestStatus::Pending->value => 'pending_request',
        SeatRequestStatus::Counteroffered->value => 'counteroffered',
        SeatRequestStatus::Waitlisted->value => 'waitlisted',
    ];

    /** Bookings that hold a seat she has not yet ridden. */
    private const array UPCOMING_BOOKINGS = [
        BookingStatus::Pending->value,
        BookingStatus::Confirmed->value,
    ];

    /**
     * @param  Collection<int, SeatRequest>  $requests  her open requests on these commutes
     * @param  Collection<int, ScheduledTrip>  $held
     */
    private function __construct(
        private readonly Collection $requests,
        private readonly Collection $held,
    ) {}

    /**
     * @param  iterable<ScheduledTrip>  $trips  every day that will be rendered on the page
     */
    public static function for(?User $viewer, iterable $trips): self
    {
        $offerIds = [];
        $earliest = null;
        $latest = null;

        foreach ($trips as $trip) {
            $offerIds[$trip->commute_offer_id] = true;
            $earliest = $earliest === null || $trip->departure_at->lessThan($earliest) ? $trip->departure_at : $earliest;
            $latest = $latest === null || $trip->departure_at->greaterThan($latest) ? $trip->departure_at : $latest;
        }

        if ($viewer === null || $offerIds === []) {
            return new self(collect(), collect());
        }

        $requests = SeatRequest::query()
            ->where('passenger_user_id', $viewer->id)
            ->whereIn('commute_offer_id', array_keys($offerIds))
            ->whereIn('status', array_keys(self::OPEN_REQUESTS))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        /*
         * Every upcoming booking she holds in the window the page covers, on ANY commute: the same
         * set the overlap rule (BOOK-17) is checked against when she asks, narrowed by a day either
         * side for the same reason {@see SameTimeBookings::overlapping()} narrows it.
         */
        $held = ScheduledTrip::query()
            ->join('bookings', 'bookings.scheduled_trip_id', '=', 'scheduled_trips.id')
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->join('users', 'users.id', '=', 'commute_offers.driver_profile_id')
            ->where('bookings.passenger_user_id', $viewer->id)
            ->whereIn('bookings.status', self::UPCOMING_BOOKINGS)
            ->whereBetween('scheduled_trips.departure_at', [$earliest->copy()->subDay(), $latest->copy()->addDay()])
            ->orderBy('bookings.id')
            ->get([
                'scheduled_trips.*',
                'bookings.id as held_booking_id',
                'bookings.seat_request_id as held_seat_request_id',
                'users.public_first_name as held_driver_first_name',
                'commute_offers.route_duration_seconds as held_route_duration_seconds',
            ])
            ->each(fn (ScheduledTrip $trip) => $trip->setRelation('commuteOffer', (new CommuteOffer)->forceFill([
                'route_duration_seconds' => $trip->getAttribute('held_route_duration_seconds'),
            ])));

        return new self($requests, $held);
    }

    /**
     * `myStatus` for one day: `none` · `pending_request` · `counteroffered` · `waitlisted` · `booked`.
     *
     * @return array{kind: string, seatRequestId: string|null, bookingId: string|null}
     */
    public function statusFor(ScheduledTrip $trip): array
    {
        $mine = $this->held->first(fn (ScheduledTrip $held): bool => $held->id === $trip->id);

        if ($mine !== null) {
            return ['kind' => 'booked', 'seatRequestId' => self::text($mine, 'held_seat_request_id'), 'bookingId' => (string) $mine->getAttribute('held_booking_id')];
        }

        $request = $this->requests->first(fn (SeatRequest $request): bool => self::covers($request, $trip));

        if ($request !== null) {
            return ['kind' => self::OPEN_REQUESTS[$request->status->value], 'seatRequestId' => $request->id, 'bookingId' => null];
        }

        return ['kind' => 'none', 'seatRequestId' => null, 'bookingId' => null];
    }

    /**
     * `overlapsBooking` for one day: the seat she already holds at that time on ANOTHER commute,
     * or null (BOOK-17). When it is set, the only action is Request to Join Waiting List.
     *
     * @return array{bookingId: string, driverFirstName: string|null, departureLocal: string|null, arrivalLocal: string|null}|null
     */
    public function overlapFor(ScheduledTrip $trip): ?array
    {
        $theirs = $this->held->first(fn (ScheduledTrip $held): bool => $held->id !== $trip->id
            && $held->commute_offer_id !== $trip->commute_offer_id
            && SameTimeBookings::overlaps($trip, $held));

        if ($theirs === null) {
            return null;
        }

        return [
            'bookingId' => (string) $theirs->getAttribute('held_booking_id'),
            'driverFirstName' => self::text($theirs, 'held_driver_first_name'),
            'departureLocal' => $theirs->departure_local?->format('Y-m-d H:i:s'),
            'arrivalLocal' => self::promisedArrivalLocal($theirs),
        ];
    }

    /**
     * The driver's promised arrival on that day's own wall clock, or null where none was promised.
     */
    public static function promisedArrivalLocal(ScheduledTrip $trip): ?string
    {
        if ($trip->promised_arrival_at === null || $trip->departure_local === null) {
            return null;
        }

        $offset = $trip->departure_at->diffInSeconds($trip->promised_arrival_at, false);

        return $trip->departure_local->copy()->addSeconds((int) $offset)->format('Y-m-d H:i:s');
    }

    /**
     * Whether an open request is about this day: a one-day request names its day; a recurring one
     * covers every day of the commute on the weekdays she asked for.
     */
    private static function covers(SeatRequest $request, ScheduledTrip $trip): bool
    {
        if ($request->commute_offer_id !== $trip->commute_offer_id) {
            return false;
        }

        if ($request->commitment === SeatRequestCommitment::EveryWeek) {
            return $request->requested_days_mask === null
                || DaysMask::fromBits((int) $request->requested_days_mask)->includesDate($trip->trip_date);
        }

        return $request->scheduled_trip_id === null || $request->scheduled_trip_id === $trip->id;
    }

    private static function text(ScheduledTrip $held, string $column): ?string
    {
        $value = $held->getAttribute($column);

        return $value === null ? null : (string) $value;
    }
}
