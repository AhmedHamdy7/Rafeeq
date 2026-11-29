<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Support\Collection;

final readonly class PausePlan
{
    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @param  Collection<int, ScheduledTrip>  $firstDay
     */
    private function __construct(
        public string $from,
        public Collection $trips,
        public Collection $firstDay,
        public int $feePiastres,
        public int $feePercent,
    ) {}

    public static function for(TripPair $pair, string $from): self
    {
        $trips = ScheduledTrip::query()
            ->whereIn('commute_offer_id', $pair->ids())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->whereDate('trip_date', '>=', $from)
            ->with(['bookings' => fn ($query) => $query->where('status', BookingStatus::Confirmed->value)->with('passenger')->orderBy('id')])
            ->orderBy('trip_date')
            ->orderBy('departure_at')
            ->orderBy('id')
            ->get();

        $firstDate = $trips->first()?->trip_date->toDateString();
        $firstDay = $trips->filter(fn (ScheduledTrip $trip): bool => $trip->trip_date->toDateString() === $firstDate)->values();

        $fee = 0;
        $percent = 0;

        foreach ($firstDay as $trip) {
            if ($trip->bookings->isEmpty()) {
                continue;
            }

            $tripPercent = DriverFees::cancelPercent($trip->departure_at);
            $percent = max($percent, $tripPercent);
            $fee += (int) $trip->bookings->sum(fn (Booking $booking): int => DriverFees::amount($booking, $tripPercent));
        }

        return new self($from, $trips, $firstDay, $fee, $fee === 0 ? 0 : $percent);
    }

    /**
     * @return Collection<int, Booking>
     */
    public function firstDayBookings(): Collection
    {
        return $this->firstDay->flatMap(fn (ScheduledTrip $trip) => $trip->bookings->each(fn (Booking $booking) => $booking->setRelation('scheduledTrip', $trip)))->values();
    }

    /**
     * @return Collection<int, Booking>
     */
    public function bookings(): Collection
    {
        return $this->trips->flatMap(fn (ScheduledTrip $trip) => $trip->bookings)->values();
    }

    /**
     * @return list<array{userId: string, firstName: string, weekdays: list<string>}>
     */
    public function riders(): array
    {
        $riders = [];

        foreach ($this->trips as $trip) {
            foreach ($trip->bookings as $booking) {
                $id = (string) $booking->passenger_user_id;
                $riders[$id] ??= ['userId' => $id, 'firstName' => (string) ($booking->passenger?->public_first_name ?? ''), 'weekdays' => []];
                $riders[$id]['weekdays'][Weekday::of($trip->trip_date)->value] = true;
            }
        }

        return array_values(array_map(function (array $rider): array {
            $rider['weekdays'] = array_values(array_filter(
                array_map(fn (Weekday $day): string => $day->value, Weekday::cases()),
                fn (string $day): bool => isset($rider['weekdays'][$day]),
            ));

            return $rider;
        }, $riders));
    }

    public function notice(): string
    {
        return $this->feePiastres === 0 ? 'free' : CommuteDays::notice($this->feePercent);
    }

    /**
     * @return array{from: string, dates: list<array{date: string, hoursAway: int}>, riders: list<array{firstName: string, weekdays: list<string>}>, feePiastres: int, notice: string, feePercent: int}
     */
    public function preview(TripPair $pair): array
    {
        return [
            'from' => $this->from,
            'dates' => collect(CommuteDays::upcoming($pair))
                ->map(fn (array $day): array => ['date' => (string) $day['date'], 'hoursAway' => (int) $day['hoursAway']])
                ->values()
                ->all(),
            'riders' => collect($this->riders())
                ->map(fn (array $rider): array => ['firstName' => (string) $rider['firstName'], 'weekdays' => collect($rider['weekdays'])->map(fn ($day): string => (string) $day)->values()->all()])
                ->values()
                ->all(),
            'feePiastres' => $this->feePiastres,
            'notice' => $this->notice(),
            'feePercent' => $this->feePercent,
        ];
    }
}
