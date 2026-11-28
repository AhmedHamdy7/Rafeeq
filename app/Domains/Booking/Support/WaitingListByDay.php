<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Support\Collection;

final class WaitingListByDay
{
    private const int UPCOMING_TRIPS = 60;

    /**
     * @return list<array<string, mixed>>
     */
    public static function for(CommuteOffer $offer): array
    {
        $trips = ScheduledTrip::query()
            ->where('commute_offer_id', $offer->getKey())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->orderBy('departure_at')
            ->orderBy('id')
            ->limit(self::UPCOMING_TRIPS)
            ->get(['id', 'trip_date', 'departure_at', 'seats_taken', 'seats_total']);

        $tripsById = $trips->keyBy('id');
        $nextTrip = $trips->groupBy(fn (ScheduledTrip $trip): string => Weekday::of($trip->trip_date)->value)
            ->map(fn (Collection $days): ScheduledTrip => $days->first());

        $bookings = Booking::query()
            ->whereIn('scheduled_trip_id', $trips->modelKeys())
            ->whereIn('status', [BookingStatus::Confirmed->value, BookingStatus::CancelledByPassenger->value])
            ->with('passenger:id,public_first_name')
            ->get(['id', 'scheduled_trip_id', 'passenger_user_id', 'status', 'pickup_label']);

        $members = GroupMember::query()
            ->whereIn('commute_group_id', $offer->group()->select('id'))
            ->whereIn('user_id', $bookings->pluck('passenger_user_id')->unique()->values()->all())
            ->get(['id', 'user_id', 'joined_at'])
            ->keyBy('user_id');

        $entries = WaitlistEntry::query()
            ->where('commute_offer_id', $offer->getKey())
            ->whereHas('seatRequest', fn ($request) => $request->whereIn('status', array_map(fn ($status) => $status->value, WaitingList::LIVE_STATUSES)))
            ->with('seatRequest.passenger.stats')
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get();

        $offers = SeatOffer::query()
            ->whereIn('seat_request_id', $entries->pluck('seat_request_id')->unique()->values()->all())
            ->whereIn('scheduled_trip_id', $trips->modelKeys())
            ->open()
            ->orderBy('created_at')
            ->get(['id', 'seat_request_id', 'scheduled_trip_id', 'head_start_until', 'widened_at']);

        $days = [];

        foreach (Weekday::inMask($offer->schedule?->days_mask) as $weekday) {
            $trip = $nextTrip->get($weekday->value);

            $days[] = [
                'weekday' => $weekday->value,
                'seatsTaken' => (int) ($trip->seats_taken ?? 0),
                'seatsTotal' => (int) ($trip->seats_total ?? $offer->seats_total),
                'booked' => self::booked($weekday, $trip, $bookings, $tripsById, $members),
                'waiting' => self::waiting($weekday, $entries, $bookings, $tripsById, $offers),
            ];
        }

        return $days;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function booked(Weekday $weekday, ?ScheduledTrip $next, Collection $bookings, Collection $trips, Collection $members): array
    {
        $onWeekday = $bookings
            ->filter(fn (Booking $booking): bool => Weekday::of($trips[$booking->scheduled_trip_id]->trip_date) === $weekday)
            ->sortBy(fn (Booking $booking): string => $trips[$booking->scheduled_trip_id]->departure_at->toIso8601String())
            ->groupBy('passenger_user_id');

        $rows = [];

        foreach ($onWeekday as $userId => $hers) {
            $confirmed = $hers->filter(fn (Booking $booking): bool => $booking->status === BookingStatus::Confirmed);

            if ($confirmed->isEmpty()) {
                continue;
            }

            $first = $confirmed->first();
            $member = $members->get($userId);

            $rows[] = [
                'membershipId' => $member?->id,
                'firstName' => $first->passenger?->public_first_name,
                'pickupLabel' => $first->pickup_label,
                'note' => self::note($hers, $first, $next, $trips, $member),
            ];
        }

        return $rows;
    }

    /**
     * @return array{kind: string, date?: string, month?: string}|null
     */
    private static function note(Collection $hers, Booking $firstConfirmed, ?ScheduledTrip $next, Collection $trips, ?GroupMember $member): ?array
    {
        $nearest = $hers->first();

        if ($nearest->status === BookingStatus::CancelledByPassenger) {
            return ['kind' => 'cant_come', 'date' => $trips[$nearest->scheduled_trip_id]->trip_date->toDateString()];
        }

        if ($next !== null && $firstConfirmed->scheduled_trip_id !== $next->getKey()) {
            return ['kind' => 'from', 'date' => $trips[$firstConfirmed->scheduled_trip_id]->trip_date->toDateString()];
        }

        return $member?->joined_at === null ? null : ['kind' => 'since', 'month' => $member->joined_at->format('Y-m')];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function waiting(Weekday $weekday, Collection $entries, Collection $bookings, Collection $trips, Collection $offers): array
    {
        $rows = [];

        foreach ($entries->filter(fn (WaitlistEntry $entry): bool => $entry->weekday === $weekday) as $entry) {
            $request = $entry->seatRequest;
            $passenger = $request?->passenger;

            $offer = $offers->first(fn (SeatOffer $offer): bool => $offer->seat_request_id === $entry->seat_request_id
                && Weekday::of($trips[$offer->scheduled_trip_id]->trip_date) === $weekday);

            $bookedDays = $bookings
                ->filter(fn (Booking $booking): bool => $booking->passenger_user_id === $request?->passenger_user_id
                    && $booking->status === BookingStatus::Confirmed)
                ->map(fn (Booking $booking): Weekday => Weekday::of($trips[$booking->scheduled_trip_id]->trip_date))
                ->unique(fn (Weekday $day): string => $day->value);

            $rows[] = [
                'seatRequestId' => (string) $entry->seat_request_id,
                'firstName' => $passenger?->public_first_name,
                'joinedAt' => $entry->joined_at->toDateString(),
                'rating' => $passenger?->stats?->avg_rating_as_passenger === null ? null : round((float) $passenger->stats->avg_rating_as_passenger, 1),
                'bookedDays' => self::weekdayValues($bookedDays),
                'offer' => $offer === null ? null : [
                    'status' => 'OFFERED',
                    'date' => $trips[$offer->scheduled_trip_id]->trip_date->toDateString(),
                    'firstToTake' => ! $offer->hasHeadStart(),
                ],
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function weekdayValues(Collection $days): array
    {
        $values = [];

        foreach (Weekday::cases() as $day) {
            if ($days->contains($day)) {
                $values[] = $day->value;
            }
        }

        return $values;
    }
}
