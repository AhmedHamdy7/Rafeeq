<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Enums\AttendanceAnswer;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Support\EveningCheck;
use App\Domains\Trip\Support\RideDaySettings;
use App\Domains\Trip\Support\RideDayTimes;
use App\Domains\Trip\Support\TripPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final readonly class EveningCheckAction
{
    private const int CHUNK = 200;

    /**
     * @return array{riders: int, drivers: int}
     */
    public function sweep(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return [
            'riders' => $this->riders($now),
            'drivers' => $this->drivers($now),
        ];
    }

    public function riders(CarbonImmutable $now): int
    {
        $date = EveningCheck::dueFor(RideDaySettings::eveningCheckHour(), $now);

        if ($date === null) {
            return 0;
        }

        $sent = 0;

        ScheduledTrip::query()
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('trip_date', $date)
            ->whereHas('bookings', fn ($query) => $query
                ->where('status', BookingStatus::Confirmed->value)
                ->whereNull('evening_check_sent_at')
                ->whereNull('attendance_answer'))
            ->with(['commuteSchedule', 'commuteOffer.driverProfile.user'])
            ->chunkById(self::CHUNK, function (Collection $trips) use ($now, &$sent): void {
                foreach ($trips as $trip) {
                    $sent += $this->checkRiders($trip, $now);
                }
            });

        return $sent;
    }

    public function checkRiders(ScheduledTrip $trip, CarbonImmutable $now, ?string $onlyBookingId = null): int
    {
        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->whereNull('evening_check_sent_at')
            ->whereNull('attendance_answer')
            ->when($onlyBookingId !== null, fn ($query) => $query->whereKey($onlyBookingId))
            ->with('passenger')
            ->orderBy('id')
            ->get();

        if ($bookings->isEmpty()) {
            return 0;
        }

        $stops = NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->orderBy('sequence')
            ->get(['booking_id', 'kind', 'sequence', 'leg_duration_seconds']);

        $driver = $trip->commuteOffer?->driverProfile?->user;
        $freeUntil = EveningCheck::freeUntil($trip);
        $free = EveningCheck::skipIsFree($trip, $now);
        $sent = 0;

        foreach ($bookings as $booking) {
            $claimed = Booking::query()
                ->whereKey($booking->getKey())
                ->whereNull('evening_check_sent_at')
                ->update(['evening_check_sent_at' => $now]) === 1;

            if (! $claimed || ! $booking->passenger instanceof User) {
                continue;
            }

            $pickup = RideDayTimes::plannedPickup($booking, $trip, $stops);

            Notifier::send($booking->passenger, NotificationType::EveningCheck, params: [
                'name' => $driver?->public_first_name ?? '',
                'time' => RideDayTimes::clockFor($pickup, $booking->passenger),
                'freeUntil' => RideDayTimes::clockFor($freeUntil, $booking->passenger),
            ], data: [
                'bookingId' => (string) $booking->getKey(),
                'tripId' => (string) $trip->getKey(),
                'pickupLocal' => (string) RideDayTimes::local($trip, $pickup),
                'freeUntilLocal' => (string) RideDayTimes::local($trip, $freeUntil),
                'skipIsFree' => $free ? '1' : '0',
            ], wording: $free ? 'evening_check' : 'evening_check_late', dedupeKey: "evening_check:{$booking->getKey()}");

            $sent++;
        }

        return $sent;
    }

    public function drivers(CarbonImmutable $now): int
    {
        $date = EveningCheck::dueFor(RideDaySettings::driverSummaryHour(), $now);

        if ($date === null) {
            return 0;
        }

        $sent = 0;

        ScheduledTrip::query()
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('trip_date', $date)
            ->whereNull('drive_tomorrow_sent_at')
            ->whereHas('bookings', fn ($query) => $query->where('status', BookingStatus::Confirmed->value))
            ->with(['commuteSchedule', 'commuteOffer.driverProfile.user'])
            ->chunkById(self::CHUNK, function (Collection $trips) use ($now, &$sent): void {
                foreach ($trips as $trip) {
                    $sent += $this->summarise($trip, $now) ? 1 : 0;
                }
            });

        return $sent;
    }

    public function summarise(ScheduledTrip $trip, CarbonImmutable $now): bool
    {
        $claimed = ScheduledTrip::query()
            ->whereKey($trip->getKey())
            ->whereNull('drive_tomorrow_sent_at')
            ->update(['drive_tomorrow_sent_at' => $now]) === 1;

        $driver = $trip->commuteOffer?->driverProfile?->user;

        if (! $claimed || ! $driver instanceof User) {
            return false;
        }

        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where(fn ($query) => $query
                ->where('status', BookingStatus::Confirmed->value)
                ->orWhere('attendance_answer', AttendanceAnswer::Away->value))
            ->get(['id', 'status', 'attendance_answer', 'price_snapshot_piastres', 'driver_amount_snapshot_piastres', 'fee_line_piastres', 'owed_rides_piastres']);

        $confirmed = $bookings->filter(fn (Booking $booking): bool => $booking->status === BookingStatus::Confirmed);
        $coming = $confirmed->filter(fn (Booking $booking): bool => $booking->attendance_answer === AttendanceAnswer::Coming)->count();
        $noAnswer = $confirmed->count() - $coming;
        $away = $bookings->filter(fn (Booking $booking): bool => $booking->attendance_answer === AttendanceAnswer::Away)->count();
        $money = TripPlan::money($confirmed);
        $leaveAt = RideDayTimes::driverStart($trip);

        Notifier::send($driver, NotificationType::DriveTomorrow, params: [
            'coming' => (string) $coming,
            'total' => (string) ($coming + $noAnswer + $away),
            'away' => (string) $away,
            'noAnswer' => (string) $noAnswer,
            'date' => $trip->trip_date->format('j/n'),
            'time' => RideDayTimes::clockFor($leaveAt, $driver),
            'collect' => (string) intdiv($money['collectPiastres'], 100),
        ], data: [
            'tripId' => (string) $trip->getKey(),
            'commuteId' => (string) $trip->commute_offer_id,
            'coming' => (string) $coming,
            'away' => (string) $away,
            'noAnswer' => (string) $noAnswer,
            'leaveAtLocal' => (string) RideDayTimes::local($trip, $leaveAt),
            'collectPiastres' => (string) $money['collectPiastres'],
        ], dedupeKey: "drive_tomorrow:{$trip->getKey()}");

        return true;
    }
}
