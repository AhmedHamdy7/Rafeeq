<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Support\WalkEstimate;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final readonly class LeaveNowReminders
{
    private const int LOOK_AHEAD_HOURS = 3;

    private const int LOOK_BACK_HOURS = 2;

    private const int DRIVER_LATE_GRACE_MINUTES = 30;

    public function riders(CarbonImmutable $now): int
    {
        $sent = 0;

        $trips = ScheduledTrip::query()
            ->whereIn('status', [
                ScheduledTripStatus::Scheduled->value,
                ScheduledTripStatus::Preparing->value,
                ScheduledTripStatus::EnRoute->value,
                ScheduledTripStatus::InProgress->value,
            ])
            ->whereBetween('departure_at', [$now->subHours(self::LOOK_BACK_HOURS), $now->addHours(self::LOOK_AHEAD_HOURS)])
            ->whereHas('bookings', fn ($query) => $query
                ->where('status', BookingStatus::Confirmed->value)
                ->whereNull('leave_now_sent_at'))
            ->with(['tripSession', 'commuteSchedule', 'commuteOffer.driverProfile.user', 'commuteOffer.vehicle'])
            ->orderBy('departure_at')
            ->limit(500)
            ->get();

        foreach ($trips as $trip) {
            $sent += $this->forTrip($trip, $now);
        }

        return $sent;
    }

    public function forTrip(ScheduledTrip $trip, CarbonImmutable $now, bool $force = false, ?string $onlyBookingId = null): int
    {
        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->whereNull('leave_now_sent_at')
            ->when($onlyBookingId !== null, fn ($query) => $query->whereKey($onlyBookingId))
            ->with(['passenger.places', 'seatRequest'])
            ->orderBy('id')
            ->get();

        if ($bookings->isEmpty()) {
            return 0;
        }

        $stops = NavigationStop::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->orderBy('sequence')
            ->get();

        $direction = $trip->relationLoaded('commuteOffer') ? $trip->commuteOffer?->direction : null;
        $session = $trip->tripSession;
        $live = $session !== null && $session->current_status->isUnderway() ? LiveStopEtas::for($trip, $stops) : null;
        $sent = 0;

        foreach ($bookings as $booking) {
            $hers = $stops->first(fn (NavigationStop $stop): bool => $stop->booking_id === $booking->getKey()
                && $stop->kind === NavigationStopKind::PassengerPickup);

            if ($hers?->reached_at !== null) {
                continue;
            }

            $pickupAt = $live !== null && $live->isLive && $hers !== null
                ? $live->etaFor($hers)
                : RideDayTimes::plannedPickup($booking, $trip, $stops);

            if ($pickupAt === null) {
                continue;
            }

            $walk = self::walkMinutes($booking, $direction);
            $due = $pickupAt->subMinutes($walk + RideDaySettings::leaveNowBufferMinutes());

            if (! $force && $now->lessThan($due)) {
                continue;
            }

            $claimed = Booking::query()
                ->whereKey($booking->getKey())
                ->whereNull('leave_now_sent_at')
                ->update(['leave_now_sent_at' => $now]) === 1;

            if (! $claimed || ! $booking->passenger instanceof User) {
                continue;
            }

            $vehicle = $trip->commuteOffer?->vehicle;

            Notifier::send($booking->passenger, NotificationType::LeaveNow, params: [
                'stop' => (string) ($booking->pickup_label ?? $hers?->label ?? ''),
                'walk' => (string) $walk,
                'name' => $trip->commuteOffer?->driverProfile?->user?->public_first_name ?? '',
                'time' => RideDayTimes::clockFor($pickupAt, $booking->passenger),
                'car' => trim(implode(' ', array_filter([$vehicle?->colour, $vehicle?->make, $vehicle?->model]))),
            ], data: [
                'bookingId' => (string) $booking->getKey(),
                'tripId' => (string) $trip->getKey(),
                'walkMinutes' => (string) $walk,
                'pickupEtaAt' => $pickupAt->toIso8601String(),
                'pickupLocal' => (string) RideDayTimes::local($trip, $pickupAt),
            ], dedupeKey: "leave_now:{$booking->getKey()}");

            $sent++;
        }

        return $sent;
    }

    public function drivers(CarbonImmutable $now): int
    {
        $minutes = RideDaySettings::driverLeaveReminderMinutes();
        $sent = 0;

        $trips = ScheduledTrip::query()
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->whereNull('leave_reminder_sent_at')
            ->whereBetween('departure_at', [$now->subMinutes(self::DRIVER_LATE_GRACE_MINUTES), $now->addHours(self::LOOK_AHEAD_HOURS)])
            ->whereHas('bookings', fn ($query) => $query->where('status', BookingStatus::Confirmed->value))
            ->with(['commuteSchedule', 'commuteOffer.driverProfile.user'])
            ->orderBy('departure_at')
            ->limit(500)
            ->get();

        foreach ($trips as $trip) {
            $sent += $this->remindDriver($trip, $now, $minutes) ? 1 : 0;
        }

        return $sent;
    }

    public function remindDriver(ScheduledTrip $trip, CarbonImmutable $now, int $minutes, bool $force = false): bool
    {
        $leaveBy = self::leaveBy($trip);

        if ($leaveBy === null || (! $force && $now->lessThan($leaveBy->subMinutes($minutes)))) {
            return false;
        }

        $claimed = ScheduledTrip::query()
            ->whereKey($trip->getKey())
            ->whereNull('leave_reminder_sent_at')
            ->update(['leave_reminder_sent_at' => $now]) === 1;

        $driver = $trip->commuteOffer?->driverProfile?->user;

        if (! $claimed || ! $driver instanceof User) {
            return false;
        }

        $plan = TripPlan::for($trip->refresh());

        Notifier::send($driver, NotificationType::LeaveNowDriver, params: [
            'minutes' => (string) max(0, (int) round($now->diffInMinutes($leaveBy, absolute: false))),
            'time' => RideDayTimes::clockFor($leaveBy, $driver),
            'riders' => self::ridersLine($plan['stops']),
        ], data: [
            'tripId' => (string) $trip->getKey(),
            'commuteId' => (string) $trip->commute_offer_id,
            'leaveAtLocal' => (string) RideDayTimes::local($trip, $leaveBy),
        ], dedupeKey: "leave_now_driver:{$trip->getKey()}");

        return true;
    }

    public static function leaveBy(ScheduledTrip $trip): ?CarbonImmutable
    {
        $start = RideDayTimes::driverStart($trip);
        $computed = Cache::get("driver-home:leave-by:{$trip->getKey()}");

        if (is_string($computed) && $start !== null) {
            $traffic = CarbonImmutable::parse($computed)->addMinutes((int) $trip->running_late_minutes);

            return $traffic->lessThan($start) ? $traffic : $start;
        }

        return $start;
    }

    public static function walkMinutes(Booking $booking, ?CommuteDirection $direction = null): int
    {
        $booking->loadMissing('seatRequest');

        if ($direction === null && $booking->relationLoaded('scheduledTrip') && $booking->scheduledTrip?->relationLoaded('commuteOffer')) {
            $direction = $booking->scheduledTrip->commuteOffer?->direction;
        }

        $from = WalkOrigin::for($booking, $direction);

        if ($from === null || $booking->pickup_lat === null) {
            return 0;
        }

        return WalkEstimate::between($from, new Coordinate((float) $booking->pickup_lat, (float) $booking->pickup_lng))->minutes;
    }

    /**
     * @param  list<array<string, mixed>>  $stops
     */
    private static function ridersLine(array $stops): string
    {
        $parts = [];

        foreach ($stops as $stop) {
            $names = array_values(array_filter(array_map(fn (array $rider): ?string => $rider['firstName'], $stop['riders'])));

            if ($names === []) {
                continue;
            }

            $parts[] = implode(', ', $names).' · '.($stop['label'] ?? '').' · '.substr((string) $stop['plannedLocal'], 11, 5);
        }

        return implode(' | ', $parts);
    }
}
