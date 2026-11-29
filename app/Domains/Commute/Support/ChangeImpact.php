<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Support\PickupEta;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final readonly class ChangeImpact
{
    public function __construct(private GeoQueryEngine $geo) {}

    /**
     * @return array<string, array{userId: string, firstName: string|null, legs: list<string>, weekdaysMask: int, lastRideDate: string|null, answerBy: CarbonImmutable|null, perLeg: array<string, array{weekdaysMask: int, previousPickupLocal: string|null, newPickupLocal: string|null, previousTimeLocal: string|null, newTimeLocal: string|null}>}>
     */
    public function riders(ChangeTerms $terms, ?CarbonImmutable $now = null, ?string $onlyUserId = null): array
    {
        $now ??= CarbonImmutable::now();
        $riders = [];

        foreach ($terms->legs as $direction => $leg) {
            $changed = $terms->changedMask($leg);

            if ($changed === 0) {
                continue;
            }

            foreach ($this->bookingsFrom($leg, $terms->effectiveFrom, $onlyUserId)->groupBy('passenger_user_id') as $userId => $bookings) {
                $hit = $bookings->filter(fn (Booking $booking): bool => ($changed & DaysMask::bitForDate($booking->scheduledTrip->trip_date)) !== 0)->values();

                if ($hit->isEmpty()) {
                    continue;
                }

                $mask = 0;

                foreach ($hit as $booking) {
                    $mask |= DaysMask::bitForDate($booking->scheduledTrip->trip_date);
                }

                $riders[$userId] ??= [
                    'userId' => (string) $userId,
                    'firstName' => $hit->first()->passenger?->public_first_name,
                    'legs' => [],
                    'weekdaysMask' => 0,
                    'lastRideDate' => null,
                    'answerBy' => null,
                    'perLeg' => [],
                ];

                $riders[$userId]['legs'][] = $direction;
                $riders[$userId]['weekdaysMask'] |= $mask;
                $riders[$userId]['perLeg'][$direction] = ['weekdaysMask' => $mask, ...$this->times($terms, $leg, $hit)];
            }
        }

        if ($riders === []) {
            return [];
        }

        $last = $this->lastRides($terms, array_keys($riders), $now);
        $deadline = ChangeAnswerDeadline::fromSettings();

        foreach ($riders as $userId => $rider) {
            $riders[$userId]['lastRideDate'] = $last[$userId] ?? null;
            $riders[$userId]['answerBy'] = $deadline->for($last[$userId] ?? null, $terms->effectiveFrom, $now);
        }

        return $riders;
    }

    /**
     * @return Collection<int, Booking>
     */
    public function bookingsFrom(CommuteOffer $leg, string $from, ?string $userId = null): Collection
    {
        return Booking::query()
            ->where('status', BookingStatus::Confirmed->value)
            ->when($userId !== null, fn ($query) => $query->where('passenger_user_id', $userId))
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->where('commute_offer_id', $leg->getKey())
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('trip_date', '>=', $from)
                ->select('id'))
            ->with(['passenger', 'scheduledTrip.commuteOffer', 'scheduledTrip.navigationStops'])
            ->orderBy('scheduled_trip_id')
            ->orderBy('id')
            ->get()
            ->sortBy(fn (Booking $booking): string => $booking->scheduledTrip->trip_date->toDateString())
            ->values();
    }

    /**
     * @param  Collection<int, Booking>  $hit
     * @return array{previousPickupLocal: string|null, newPickupLocal: string|null, previousTimeLocal: string|null, newTimeLocal: string|null}
     */
    private function times(ChangeTerms $terms, CommuteOffer $leg, Collection $hit): array
    {
        $newMask = $terms->newMask($leg);
        $kept = $hit->first(fn (Booking $booking): bool => ($newMask & DaysMask::bitForDate($booking->scheduledTrip->trip_date)) !== 0);
        $booking = $kept ?? $hit->first();
        $bit = DaysMask::bitForDate($booking->scheduledTrip->trip_date);
        $shift = $terms->shiftSeconds($leg, $bit);
        $row = $terms->row($leg, $bit);
        $old = $leg->isReturn() ? ($row?->promised_departure_time ?? $row?->departure_time) : $row?->promised_arrival_time;
        $new = $leg->isReturn() ? ($terms->leaveAt ?? $old) : ($terms->arriveBy ?? $old);

        $previous = PickupEta::local($booking->scheduledTrip, PickupEta::forBooking($this->geo, $booking, $booking->scheduledTrip->navigationStops));

        return [
            'previousPickupLocal' => $previous,
            'newPickupLocal' => $kept === null || $previous === null ? null : CarbonImmutable::parse($previous)->addSeconds($shift)->format('Y-m-d H:i:s'),
            'previousTimeLocal' => $old === null ? null : (string) $old,
            'newTimeLocal' => $kept === null || $new === null ? null : (string) $new,
        ];
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    private function lastRides(ChangeTerms $terms, array $userIds, CarbonImmutable $now): array
    {
        $rows = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->whereIn('bookings.passenger_user_id', $userIds)
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trips.commute_offer_id', array_map(fn (CommuteOffer $leg): string => (string) $leg->getKey(), array_values($terms->legs)))
            ->where('scheduled_trips.trip_date', '<', $terms->effectiveFrom)
            ->where('scheduled_trips.trip_date', '>=', $now->setTimezone(ChangeAnswerDeadline::TIMEZONE)->toDateString())
            ->groupBy('bookings.passenger_user_id')
            ->selectRaw('bookings.passenger_user_id as user_id, MAX(scheduled_trips.trip_date) as last_date')
            ->get();

        $last = [];

        foreach ($rows as $row) {
            $last[(string) $row->user_id] = CarbonImmutable::parse((string) $row->last_date)->toDateString();
        }

        return $last;
    }
}
