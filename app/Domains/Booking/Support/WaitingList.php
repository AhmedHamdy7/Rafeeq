<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class WaitingList
{
    public const array LIVE_STATUSES = [
        SeatRequestStatus::Waitlisted,
        SeatRequestStatus::Approved,
    ];

    /**
     * @param  list<Weekday>  $weekdays
     */
    public static function join(SeatRequest $request, array $weekdays, ?CarbonInterface $joinedAt = null): void
    {
        if ($weekdays === []) {
            return;
        }

        $at = $joinedAt ?? now();

        WaitlistEntry::query()->insertOrIgnore(array_map(fn (Weekday $day): array => [
            'id' => (string) Str::ulid(),
            'seat_request_id' => $request->getKey(),
            'commute_offer_id' => $request->commute_offer_id,
            'weekday' => $day->value,
            'joined_at' => $at,
        ], array_values(array_unique($weekdays, SORT_REGULAR))));
    }

    public static function joinAll(SeatRequest $request, ?CarbonInterface $joinedAt = null): void
    {
        self::join($request, self::weekdaysFor($request), $joinedAt);
    }

    /**
     * @param  list<Weekday>|null  $weekdays
     */
    public static function leave(SeatRequest $request, ?array $weekdays = null): int
    {
        return WaitlistEntry::query()
            ->where('seat_request_id', $request->getKey())
            ->when($weekdays !== null, fn (Builder $query) => $query->whereIn('weekday', array_map(fn (Weekday $day): string => $day->value, $weekdays)))
            ->delete();
    }

    public static function afterSeatTaken(SeatRequest $request, SeatOfferScope $scope, Weekday $weekday): void
    {
        if ($request->status !== SeatRequestStatus::Approved
            || $request->scheduled_trip_id !== null
            || $request->commitment !== SeatRequestCommitment::EveryWeek) {
            self::leave($request);

            return;
        }

        if ($scope === SeatOfferScope::EveryWeekday) {
            self::leave($request, [$weekday]);
        }
    }

    /**
     * @param  list<string>  $seatRequestIds
     */
    public static function leaveAll(array $seatRequestIds): void
    {
        if ($seatRequestIds !== []) {
            WaitlistEntry::query()->whereIn('seat_request_id', $seatRequestIds)->delete();
        }
    }

    /**
     * @return list<Weekday>
     */
    public static function weekdays(SeatRequest $request): array
    {
        $entries = $request->relationLoaded('waitlistEntries')
            ? $request->waitlistEntries
            : WaitlistEntry::query()->where('seat_request_id', $request->getKey())->get(['weekday']);

        return array_values(array_filter(
            Weekday::cases(),
            fn (Weekday $day): bool => $entries->contains(fn (WaitlistEntry $entry): bool => $entry->weekday === $day),
        ));
    }

    public static function isWaiting(SeatRequest $request): bool
    {
        return in_array($request->status, self::LIVE_STATUSES, true) && self::weekdays($request) !== [];
    }

    /**
     * @return list<Weekday>
     */
    public static function weekdaysFor(SeatRequest $request): array
    {
        if ($request->scheduled_trip_id !== null) {
            $date = ScheduledTrip::query()->whereKey($request->scheduled_trip_id)->value('trip_date');

            return $date === null ? [] : [Weekday::of(now()->parse($date))];
        }

        if ($request->requested_days_mask !== null) {
            return Weekday::inMask($request->requested_days_mask);
        }

        return Weekday::cases();
    }

    /**
     * @param  Builder<SeatRequest>  $query
     */
    public static function waitingOn(Builder $query, string $commuteOfferId, Weekday $weekday): void
    {
        $query->whereIn('seat_requests.status', array_map(fn (SeatRequestStatus $status): string => $status->value, self::LIVE_STATUSES))
            ->whereExists(fn ($entries) => $entries->selectRaw('1')
                ->from('waitlist_entries')
                ->whereColumn('waitlist_entries.seat_request_id', 'seat_requests.id')
                ->where('waitlist_entries.commute_offer_id', $commuteOfferId)
                ->where('waitlist_entries.weekday', $weekday->value));
    }
}
