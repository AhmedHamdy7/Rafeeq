<?php

namespace App\Domains\Trip\Support;

use App\Domains\Geo\Support\Haversine;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\ValueObjects\TripPosition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class DropoffGeofence
{
    private const int DWELL_TTL_SECONDS = 3600;

    /**
     * @param  list<TripPosition>  $positions  sorted oldest first
     * @return list<string> booking ids whose drop-off is reached
     */
    public static function reached(TripSession $session, array $positions): array
    {
        $dropoffs = NavigationStop::query()
            ->join('attendance', 'attendance.booking_id', '=', 'occurrence_navigation_stops.booking_id')
            ->where('occurrence_navigation_stops.scheduled_trip_id', $session->scheduled_trip_id)
            ->where('occurrence_navigation_stops.kind', NavigationStopKind::PassengerDropoff->value)
            ->whereNull('occurrence_navigation_stops.reached_at')
            ->whereIn('attendance.status', [AttendanceStatus::Present->value, AttendanceStatus::Late->value])
            ->whereNotNull('attendance.checked_in_at')
            ->whereNull('attendance.checked_out_at')
            ->get(['occurrence_navigation_stops.booking_id', 'occurrence_navigation_stops.lat', 'occurrence_navigation_stops.lng']);

        if ($dropoffs->isEmpty()) {
            return [];
        }

        $radius = RideDaySettings::dropoffGeofenceMeters();
        $dwell = RideDaySettings::dropoffDwellSeconds();
        $reached = [];

        foreach ($dropoffs as $dropoff) {
            $bookingId = (string) $dropoff->booking_id;
            $key = "trip:{$session->getKey()}:dwell:{$bookingId}";
            $point = new Coordinate((float) $dropoff->lat, (float) $dropoff->lng);
            $since = Cache::get($key);

            foreach ($positions as $position) {
                $inside = Haversine::between(new Coordinate($position->lat, $position->lng), $point)->metres <= $radius;
                $at = CarbonImmutable::instance($position->recordedAt);

                if (! $inside) {
                    $since = null;

                    continue;
                }

                $since ??= $at->toIso8601String();

                if (CarbonImmutable::parse($since)->diffInSeconds($at, absolute: false) >= $dwell) {
                    $reached[] = $bookingId;

                    break;
                }
            }

            $since === null || in_array($bookingId, $reached, true)
                ? Cache::forget($key)
                : Cache::put($key, $since, self::DWELL_TTL_SECONDS);
        }

        return $reached;
    }
}
