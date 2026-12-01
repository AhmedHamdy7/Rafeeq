<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\TripWaitTimer;
use Illuminate\Support\Facades\Cache;

/**
 * The driver's live bar on Home while the run is under way (TLiveBar, TLiveBarWait, TLiveBarDrop):
 * "Rehab Gate 2 · 4 min / Next: Sara and Mariam at 7:15 AM", "Waiting for Sara · 4:12 / Rehab Gate 2
 * · Mariam is in", "Smart Village B6 · 22 min / 3 on board · arrive 7:54 AM". Read from the same drive
 * view as `GET /trips/{trip}` and the lock screen, so the three never disagree.
 */
final class DriverLiveBar
{
    public const string TO_PICKUP = 'to_pickup';

    public const string WAITING = 'waiting';

    public const string TO_DROPOFF = 'to_dropoff';

    private const int CACHE_SECONDS = 15;

    /**
     * @return array{phase: string, nextStop: array{label: string|null, etaMinutes: int|null, plannedLocal: string|null}|null, nextRiders: list<string>, waitingFor: array{firstName: string|null, graceEndsAt: string}|null, inCar: list<string>, onBoard: list<string>, arriveEtaLocal: string|null}|null
     */
    public static function for(ScheduledTrip $trip): ?array
    {
        $session = $trip->tripSession;

        if ($session === null || ! $session->current_status->isUnderway()) {
            return null;
        }

        /*
         * Home is read often and its query budget is tight; the bar is a few seconds of live state.
         * Keyed on what moves it without a query (the run's status, its last change and last GPS
         * point), so a new position or step is seen on the next read, and on a 15 s clock otherwise.
         */
        $key = sprintf(
            'driver-live-bar:%s:%s:%s:%s:%s',
            $trip->getKey(),
            (int) Cache::get(self::versionKey((string) $trip->getKey()), 0),
            $session->current_status->value,
            $session->updated_at?->getTimestamp() ?? 0,
            $session->last_location_at?->getTimestamp() ?? 0,
        );

        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => self::build($trip));
    }

    /**
     * @return array{phase: string, nextStop: array{label: string|null, etaMinutes: int|null, plannedLocal: string|null}|null, nextRiders: list<string>, waitingFor: array{firstName: string|null, graceEndsAt: string}|null, inCar: list<string>, onBoard: list<string>, arriveEtaLocal: string|null}
     */
    private static function build(ScheduledTrip $trip): array
    {
        $session = $trip->tripSession;

        $view = DriveView::for($session->setRelation('scheduledTrip', $trip));
        $stops = collect($view['stops']);
        $next = $view['nextStop'];

        $people = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->with(['passenger', 'attendance'])
            ->get()
            ->keyBy(fn (Booking $booking): string => (string) $booking->getKey());
        $name = fn (?string $bookingId): ?string => $bookingId === null ? null : $people->get($bookingId)?->passenger?->public_first_name;
        $aboard = fn (Booking $booking): bool => $booking->attendance !== null
            && in_array($booking->attendance->status, [AttendanceStatus::Present, AttendanceStatus::Late], true)
            && $booking->attendance->checked_in_at !== null
            && $booking->attendance->checked_out_at === null;

        $timer = TripWaitTimer::query()
            ->where('trip_session_id', $session->getKey())
            ->whereNull('outcome')
            ->latest('started_at')
            ->first();

        $nextKind = $next === null ? null : (string) $next['kind'];
        $phase = match (true) {
            $timer !== null => self::WAITING,
            $nextKind === NavigationStopKind::PassengerPickup->value => self::TO_PICKUP,
            default => self::TO_DROPOFF,
        };

        $sameStop = $next === null ? collect() : $stops->filter(fn (array $stop): bool => $stop['label'] === $next['label']
            && $stop['kind'] === NavigationStopKind::PassengerPickup->value);
        $waitingStop = $timer === null ? null : $stops->first(fn (array $stop): bool => $stop['bookingId'] === (string) $timer->booking_id
            && $stop['kind'] === NavigationStopKind::PassengerPickup->value);
        $inCar = $waitingStop === null ? [] : $stops
            ->filter(fn (array $stop): bool => $stop['label'] === $waitingStop['label'] && $stop['kind'] === NavigationStopKind::PassengerPickup->value)
            ->map(fn (array $stop): ?Booking => $stop['bookingId'] === null ? null : $people->get($stop['bookingId']))
            ->filter(fn (?Booking $booking): bool => $booking !== null && $aboard($booking))
            ->map(fn (Booking $booking): ?string => $booking->passenger?->public_first_name);
        $end = $stops->last(fn (array $stop): bool => $stop['kind'] === NavigationStopKind::DriverEnd->value);

        return [
            'phase' => $phase,
            'nextStop' => $next === null ? null : [
                'label' => $next['label'] === null ? null : (string) $next['label'],
                'etaMinutes' => $next['etaMinutes'] === null ? null : (int) $next['etaMinutes'],
                'plannedLocal' => ($stops->firstWhere('id', $next['id'])['plannedLocal'] ?? null) === null ? null : (string) $stops->firstWhere('id', $next['id'])['plannedLocal'],
            ],
            'nextRiders' => self::names($sameStop->pluck('bookingId')->map($name)),
            'waitingFor' => $timer === null ? null : [
                'firstName' => $name((string) $timer->booking_id),
                'graceEndsAt' => $timer->expiresAt()->toIso8601String(),
            ],
            'inCar' => self::names($inCar),
            'onBoard' => self::names($people->filter($aboard)->map(fn (Booking $booking): ?string => $booking->passenger?->public_first_name)),
            'arriveEtaLocal' => $end === null || $end['etaLocal'] === null ? null : (string) $end['etaLocal'],
        ];
    }

    /**
     * Anything the lock screen is refreshed for (a check-in, a wait, a drop-off, a position) moves
     * the bar too.
     */
    public static function changed(string $scheduledTripId): void
    {
        $key = self::versionKey($scheduledTripId);

        Cache::add($key, 0, 86_400);
        Cache::increment($key);
    }

    private static function versionKey(string $scheduledTripId): string
    {
        return "driver-live-bar:version:{$scheduledTripId}";
    }

    /**
     * @param  iterable<mixed>  $names
     * @return list<string>
     */
    private static function names(iterable $names): array
    {
        $list = [];

        foreach ($names as $name) {
            if (is_string($name) && $name !== '') {
                $list[] = $name;
            }
        }

        return $list;
    }
}
