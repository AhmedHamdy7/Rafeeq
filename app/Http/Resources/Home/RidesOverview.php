<?php

namespace App\Http\Resources\Home;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\Support\HomePriority;
use App\Domains\Card\Support\NextBoundary;
use App\Domains\Card\Support\SeatRequestCardState;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Commute\Support\CommuteSnapshot;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Shared\Enums\Weekday;
use App\Http\Resources\JourneyCard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final readonly class RidesOverview
{
    public const int ROWS = 3;

    private const string TIMEZONE = 'Africa/Cairo';

    public function __construct(private PassengerHome $home) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(Request $request, NextBoundary $boundary): array
    {
        ['asks' => $asks, 'demands' => $demands, 'candidates' => $candidates] = $this->home->load($request, $boundary);

        $answers = array_values(array_filter($candidates, fn (HomeCandidate $candidate): bool => in_array($candidate->kind, [CardKind::SeatRequest->value, CardKind::SeatOffer->value], true)
            && $candidate->card->reason !== PassengerCardReason::OnWaitingList));
        $next = array_values(array_filter($candidates, fn (HomeCandidate $candidate): bool => $candidate->kind === CardKind::Booking->value))[0] ?? null;

        return [
            'next' => $next?->toArray(),
            'requests' => [
                'stack' => HomePriority::stack($answers),
                'top' => count($answers) === 1 ? $answers[0]->toArray() : null,
                'count' => count($answers),
            ],
            'waitingLists' => $this->waitingLists($asks['requests']),
            'watching' => $demands->map(fn (CommuteDemand $demand): array => [
                'demandId' => (string) $demand->id,
                'originLabel' => $demand->origin_label,
                'destinationLabel' => $demand->destination_label,
                'state' => 'watching',
                'matchCount' => (int) $demand->getAttribute('match_count'),
            ])->values()->all(),
            'bookedThisWeek' => $this->bookedThisWeek((string) $request->user()->id),
            'needsYouCount' => count(array_filter($candidates, fn (HomeCandidate $candidate): bool => $candidate->card->needsYou())),
        ];
    }

    /**
     * @param  list<SeatRequest>  $requests
     * @return list<array{commuteId: string, seatRequestId: string, driverFirstName: string|null, weekdays: list<string>, card: array<string, mixed>}>
     */
    private function waitingLists(array $requests): array
    {
        $rows = [];

        foreach ($requests as $request) {
            if ($request->status !== SeatRequestStatus::Waitlisted) {
                continue;
            }

            $commuteId = (string) $request->commute_offer_id;
            $departure = $request->getAttribute('trip_departure_at');
            $weekdays = $request->requested_days_mask !== null
                ? array_map(fn (Weekday $day): string => $day->value, Weekday::inMask((int) $request->requested_days_mask))
                : ($departure === null ? [] : [Weekday::of(CarbonImmutable::parse((string) $departure, 'UTC')->setTimezone(self::TIMEZONE))->value]);

            if (isset($rows[$commuteId])) {
                $rows[$commuteId]['weekdays'] = array_values(array_unique([...$rows[$commuteId]['weekdays'], ...$weekdays]));

                continue;
            }

            $rows[$commuteId] = [
                'commuteId' => $commuteId,
                'seatRequestId' => (string) $request->id,
                'driverFirstName' => $request->getAttribute('driver_first_name'),
                'weekdays' => $weekdays,
                'card' => SeatRequestCardState::forPassenger($request->status, $request->updated_at)->toArray(),
            ];
        }

        return array_values($rows);
    }

    /**
     * @return array{items: list<array{bookingId: string, date: string, time: string, driverFirstName: string|null, from: string|null, to: string|null, direction: string|null}>, total: int}
     */
    private function bookedThisWeek(string $userId): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $friday = $today->addDays((5 - $today->dayOfWeek + 7) % 7);

        $rows = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->join('users as drivers', 'drivers.id', '=', 'commute_offers.driver_profile_id')
            ->where('bookings.passenger_user_id', $userId)
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->whereBetween('scheduled_trips.trip_date', [$today->toDateString(), $friday->toDateString()])
            ->where('scheduled_trips.departure_at', '>=', now())
            ->orderBy('scheduled_trips.departure_at')
            ->orderBy('bookings.id')
            ->limit(self::ROWS)
            ->selectRaw('count(*) over () as week_total')
            ->addSelect(['bookings.id', 'scheduled_trips.departure_at', 'scheduled_trips.commute_offer_id', 'commute_offers.direction', 'drivers.public_first_name as driver_first_name'])
            ->toBase()
            ->get();

        $offers = CommuteSnapshot::many($rows->pluck('commute_offer_id')->map(fn ($id): string => (string) $id));

        return [
            'items' => $this->items($rows, $offers),
            'total' => (int) ($rows->first()?->week_total ?? 0),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  Collection<string, mixed>  $offers
     * @return list<array{bookingId: string, date: string, time: string, driverFirstName: string|null, from: string|null, to: string|null, direction: string|null}>
     */
    private function items(Collection $rows, Collection $offers): array
    {
        $items = [];

        foreach ($rows as $row) {
            $local = CarbonImmutable::parse((string) $row->departure_at, 'UTC')->setTimezone(self::TIMEZONE);
            $offer = $offers->get((string) $row->commute_offer_id);
            $route = $offer === null ? ['originLabel' => null, 'destinationLabel' => null] : JourneyCard::route($offer);

            $items[] = [
                'bookingId' => (string) $row->id,
                'date' => $local->toDateString(),
                'time' => $local->format('H:i'),
                'driverFirstName' => $row->driver_first_name === null ? null : (string) $row->driver_first_name,
                'from' => $route['originLabel'],
                'to' => $route['destinationLabel'],
                'direction' => $row->direction === null ? null : (string) $row->direction,
            ];
        }

        return $items;
    }
}
