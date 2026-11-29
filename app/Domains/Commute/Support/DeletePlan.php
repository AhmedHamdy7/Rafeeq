<?php

namespace App\Domains\Commute\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final readonly class DeletePlan
{
    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     */
    private function __construct(
        public Collection $trips,
        public ?ScheduledTrip $nextDrive,
        public int $feePercent,
        public int $feePiastres,
    ) {}

    public static function for(TripPair $pair): self
    {
        $trips = ScheduledTrip::query()
            ->whereIn('commute_offer_id', $pair->ids())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->whereHas('bookings', fn ($query) => $query->where('status', BookingStatus::Confirmed->value))
            ->with(['bookings' => fn ($query) => $query->where('status', BookingStatus::Confirmed->value)->with('passenger')->orderBy('id')])
            ->orderBy('departure_at')
            ->orderBy('id')
            ->get();

        $next = $trips->first();
        $percent = self::percent($next?->departure_at);

        return new self(
            $trips,
            $next,
            $percent,
            $next === null ? 0 : (int) $next->bookings->sum(fn (Booking $booking): int => DriverFees::amount($booking, $percent)),
        );
    }

    public static function percent(?CarbonInterface $departureAt): int
    {
        if ($departureAt === null) {
            return 0;
        }

        $hours = now()->diffInMinutes($departureAt, absolute: false) / 60;

        return match (true) {
            $hours >= FeeSettings::driverDeleteFreeHours() => 0,
            $hours < FeeSettings::driverDeleteLateHours() => FeeSettings::driverDeleteLatePercent(),
            default => FeeSettings::driverDeletePartialPercent(),
        };
    }

    public function notice(): string
    {
        return match (true) {
            $this->feePiastres === 0 => 'free',
            $this->feePercent >= FeeSettings::driverDeleteLatePercent() => 'late',
            default => 'partial',
        };
    }

    /**
     * @return array{riders: list<array{firstName: string, weekdays: list<string>}>, nextDriveAt: string|null, nextDriveAtLocal: string|null, hoursAway: int|null, feePiastres: int, notice: string, feePercent: int}
     */
    public function preview(): array
    {
        $riders = [];

        foreach ($this->trips as $trip) {
            foreach ($trip->bookings as $booking) {
                $id = (string) $booking->passenger_user_id;
                $riders[$id] ??= ['firstName' => (string) ($booking->passenger?->public_first_name ?? ''), 'weekdays' => []];
                $riders[$id]['weekdays'][Weekday::of($trip->trip_date)->value] = true;
            }
        }

        return [
            'riders' => collect($riders)
                ->map(fn (array $rider): array => [
                    'firstName' => (string) $rider['firstName'],
                    'weekdays' => collect(Weekday::cases())
                        ->filter(fn (Weekday $day): bool => isset($rider['weekdays'][$day->value]))
                        ->map(fn (Weekday $day): string => $day->value)
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
            'nextDriveAt' => $this->nextDrive?->departure_at?->toIso8601String(),
            'nextDriveAtLocal' => $this->nextDrive?->departure_local?->format('Y-m-d H:i:s'),
            'hoursAway' => $this->nextDrive === null ? null : CommuteDays::hoursAway($this->nextDrive->departure_at),
            'feePiastres' => $this->feePiastres,
            'notice' => $this->notice(),
            'feePercent' => $this->feePiastres === 0 ? 0 : $this->feePercent,
        ];
    }
}
