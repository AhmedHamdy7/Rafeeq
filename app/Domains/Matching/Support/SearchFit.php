<?php

namespace App\Domains\Matching\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Support\AutoBook;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;

final class SearchFit
{
    public const string TIMEZONE = 'Africa/Cairo';

    /** @var list<string> */
    private array $asked;

    private ?string $bestWalk = null;

    private ?string $cheapest = null;

    private ?string $earliest = null;

    /** @var list<string> */
    private array $morningDrivers = [];

    private bool $riderQualifies = false;

    /**
     * @param  list<MatchResult>  $results
     */
    public function __construct(array $results, private readonly ?User $viewer, private readonly SearchCriteria $criteria)
    {
        $this->asked = self::askedDates($criteria);
        $walks = [];
        $prices = [];
        $arrivals = [];

        foreach ($results as $result) {
            $id = (string) $result->offer->id;
            $prices[$id] = (int) $result->trip->seat_price_piastres;
            $arrivals[$id] = $result->trip->promised_arrival_at?->setTimezone(self::TIMEZONE)->format('H:i') ?? '99:99';

            if ($this->daysWithSeat($result) > 0) {
                $walks[$id] = (float) $result->score->walkMinutes;
            }
        }

        $this->bestWalk = self::minKey($walks);

        if (count($prices) > 1) {
            $this->cheapest = self::minKey($prices);
            $this->earliest = self::minKey($arrivals);
        }

        if ($viewer !== null && $criteria->direction === CommuteDirection::Return) {
            $going = array_values(array_filter(array_map(fn (MatchResult $result): ?string => $result->offer->return_of_commute_id, $results)));
            $this->morningDrivers = $going === [] ? [] : Booking::query()
                ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
                ->where('bookings.passenger_user_id', $viewer->id)
                ->where('bookings.status', BookingStatus::Confirmed->value)
                ->whereIn('scheduled_trips.commute_offer_id', $going)
                ->distinct()
                ->pluck('scheduled_trips.commute_offer_id')
                ->map(fn ($id): string => (string) $id)
                ->all();
        }

        $this->riderQualifies = $viewer !== null
            && array_filter($results, fn (MatchResult $result): bool => (bool) $result->offer->auto_book_enabled) !== []
            && AutoBook::riderOf($viewer);
    }

    /**
     * @return list<string>
     */
    public static function askedDates(SearchCriteria $criteria): array
    {
        if ($criteria->dates !== []) {
            return $criteria->dates;
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $dates = [];

        for ($offset = 0; $offset < 7; $offset++) {
            $day = $today->addDays($offset);

            if ($criteria->days->includesDate($day)) {
                $dates[] = $day->toDateString();
            }
        }

        sort($dates);

        return $dates;
    }

    /**
     * @return array{summary: list<string>, label: string|null, days: list<array{date: string, weekday: string, state: string}>, daysWithSeat: int, daysAsked: int}
     */
    public function fitFor(MatchResult $result): array
    {
        $days = $this->days($result);
        $withSeat = count(array_filter($days, fn (array $day): bool => $day['state'] === 'seat'));
        $full = count(array_filter($days, fn (array $day): bool => $day['state'] === 'full'));
        $asked = count($days);
        $id = (string) $result->offer->id;

        $summary = [];

        foreach ([
            'shortest_walk' => $id === $this->bestWalk,
            'earliest_arrival' => $id === $this->earliest,
            'cheapest' => $id === $this->cheapest,
            'all_your_days' => $asked > 0 && $withSeat === $asked,
            "your_days:{$withSeat}" => $withSeat > 0 && $withSeat < $asked,
            'full_on_your_days' => $withSeat === 0 && $full > 0,
            'waiting_list' => $withSeat === 0 && $full > 0,
        ] as $code => $applies) {
            if ($applies && count($summary) < 2) {
                $summary[] = (string) $code;
            }
        }

        $label = match (true) {
            $id === $this->bestWalk => 'best_walk',
            $asked > 0 && $withSeat === $asked => 'every_day',
            $withSeat === 0 && $full > 0 => 'waiting_list',
            $id === $this->cheapest => 'cheapest',
            in_array((string) $result->offer->return_of_commute_id, $this->morningDrivers, true) => 'your_morning_driver',
            default => null,
        };

        return [
            'summary' => $summary,
            'label' => $label,
            'days' => $days,
            'daysWithSeat' => $withSeat,
            'daysAsked' => $asked,
        ];
    }

    public function instantBook(MatchResult $result): bool
    {
        return $this->riderQualifies && (bool) $result->offer->auto_book_enabled && $result->dropOffPoint !== null;
    }

    private function daysWithSeat(MatchResult $result): int
    {
        return count(array_filter($this->days($result), fn (array $day): bool => $day['state'] === 'seat'));
    }

    /**
     * @return list<array{date: string, weekday: string, state: string}>
     */
    private function days(MatchResult $result): array
    {
        $byDate = [];

        foreach ([$result->trip, ...$result->otherDays] as $trip) {
            $byDate[$trip->trip_date->toDateString()] ??= $trip;
        }

        $mask = DaysMask::fromBits((int) ($result->trip->commuteSchedule?->days_mask ?? 0));
        $days = [];

        foreach ($this->asked as $date) {
            $day = CarbonImmutable::parse($date, self::TIMEZONE);
            $trip = $byDate[$date] ?? null;

            $days[] = [
                'date' => $date,
                'weekday' => Weekday::of($day)->value,
                'state' => match (true) {
                    $trip instanceof ScheduledTrip => (int) $trip->seats_taken >= (int) $trip->seats_total ? 'full' : 'seat',
                    $this->criteria->dates === [] && $mask->includesDate($day) => 'seat',
                    default => 'no_drive',
                },
            ];
        }

        return $days;
    }

    /**
     * @param  array<string, int|float|string>  $values
     */
    private static function minKey(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        asort($values);

        return (string) array_key_first($values);
    }
}
