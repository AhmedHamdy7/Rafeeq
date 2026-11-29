<?php

namespace App\Domains\Reliability\Support;

use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Enums\ReliabilityRole;
use App\Domains\Reliability\Models\ReliabilityEvent;
use Illuminate\Support\Collection;

final class ReliabilityCounts
{
    /**
     * @param  Collection<int, ReliabilityEvent>  $events
     * @return array{onTime: array{done: int, of: int}, late: int, daysCancelled: array{count: int, noticeHours: int|null}, ridersLeftWaiting: int}
     */
    public static function for(string $userId, ReliabilityRole $role, Collection $events): array
    {
        $since = now()->subDays(ReliabilitySettings::windowDays());
        $counting = $events->filter(fn (ReliabilityEvent $event): bool => $event->counts() && $event->occurred_at->gte($since));
        $late = $counting->filter(fn (ReliabilityEvent $event): bool => in_array($event->kind, [ReliabilityEventKind::DriverLate, ReliabilityEventKind::PassengerLate], true))->count();
        $cancelled = $counting->filter(fn (ReliabilityEvent $event): bool => $event->kind === ReliabilityEventKind::DriverCancelledDay)->values();
        $waiting = $counting->filter(fn (ReliabilityEvent $event): bool => in_array($event->kind, [ReliabilityEventKind::DriverLateCausedExit, ReliabilityEventKind::DriverAbandonedActiveTrip, ReliabilityEventKind::PassengerNoShow], true))->count();

        $drives = $role === ReliabilityRole::Driver
            ? ScheduledTrip::query()
                ->whereIn('commute_offer_id', fn ($query) => $query->select('id')->from('commute_offers')->where('driver_profile_id', $userId))
                ->where('status', ScheduledTripStatus::Completed->value)
                ->where('departure_at', '>=', $since)
                ->count()
            : 0;

        $latest = $cancelled->first();
        $notice = null;

        if ($latest !== null && $latest->scheduled_trip_id !== null) {
            $departure = ScheduledTrip::query()->whereKey($latest->scheduled_trip_id)->value('departure_at');
            $notice = $departure === null ? null : (int) max(0, floor($latest->occurred_at->diffInMinutes($departure, false) / 60));
        }

        return [
            'onTime' => ['done' => (int) max(0, $drives - $late), 'of' => $drives],
            'late' => $late,
            'daysCancelled' => ['count' => $cancelled->count(), 'noticeHours' => $notice],
            'ridersLeftWaiting' => $waiting,
        ];
    }

    public static function weightOf(ReliabilityEvent $event): string
    {
        $full = match ($event->kind) {
            ReliabilityEventKind::DriverCancelledDay, ReliabilityEventKind::DriverCancelledBooking, ReliabilityEventKind::DriverDisplacedPassenger => ReliabilitySettings::driverCancelShortNotice(),
            ReliabilityEventKind::PassengerCancelledLate => ReliabilitySettings::passengerCancelShortNotice(),
            default => (int) $event->weight,
        };

        return (int) $event->weight < $full ? 'light' : 'full';
    }
}
