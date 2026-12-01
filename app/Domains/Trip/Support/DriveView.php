<?php

namespace App\Domains\Trip\Support;

use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use App\Domains\Trip\Enums\NavigationStopKind;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Models\TripWaitTimer;
use Carbon\CarbonImmutable;

final class DriveView
{
    /**
     * @return array{stops: list<array<string, mixed>>, endingEarly: list<array<string, mixed>>, nextStop: array<string, mixed>|null, graceEndsAt: string|null, graceEndsAtLocal: string|null}
     */
    public static function for(TripSession $session): array
    {
        $trip = $session->scheduledTrip;

        if ($trip === null) {
            return ['stops' => [], 'endingEarly' => [], 'nextStop' => null, 'graceEndsAt' => null, 'graceEndsAtLocal' => null];
        }

        $trip->loadMissing(['tripSession', 'commuteSchedule']);

        $stops = app(BuildNavigationItineraryAction::class)->forTrip($trip);
        $live = LiveStopEtas::for($trip, $stops);
        $late = (int) $trip->running_late_minutes;
        $now = CarbonImmutable::now();

        $hints = $stops->filter(fn (NavigationStop $stop): bool => in_array($stop->kind, [NavigationStopKind::DriverStart, NavigationStopKind::DriverEnd], true))
            ->pluck('label')->all();
        $startedAt = $session->started_at === null ? null : CarbonImmutable::instance($session->started_at);

        $rows = $stops->map(function (NavigationStop $stop) use ($live, $trip, $late, $startedAt, $hints): array {
            $doneAt = $stop->reached_at === null
                ? ($stop->kind === NavigationStopKind::DriverStart ? $startedAt : null)
                : CarbonImmutable::instance($stop->reached_at);
            $eta = $live->isLive ? $live->etaFor($stop) : ($stop->eta_at === null ? null : CarbonImmutable::instance($stop->eta_at)->addMinutes($late));

            return [
                'id' => (string) $stop->getKey(),
                'kind' => $stop->kind->value,
                'bookingId' => $stop->booking_id === null ? null : (string) $stop->booking_id,
                'label' => $stop->label,
                'shortLabel' => ShortLabel::of($stop->label, $hints),
                'plannedLocal' => RideDayTimes::local($trip, $stop->eta_at === null ? null : CarbonImmutable::instance($stop->eta_at)->addMinutes($late)),
                'etaLocal' => RideDayTimes::local($trip, $eta),
                'done' => $doneAt !== null,
                'doneAtLocal' => RideDayTimes::local($trip, $doneAt),
            ];
        })->values()->all();

        $next = $stops->first(fn (NavigationStop $stop): bool => $stop->reached_at === null && $stop->kind !== NavigationStopKind::DriverStart);
        $nextEta = $next === null ? null : ($live->isLive ? $live->etaFor($next) : ($next->eta_at === null ? null : CarbonImmutable::instance($next->eta_at)->addMinutes($late)));

        $timer = TripWaitTimer::query()
            ->where('trip_session_id', $session->getKey())
            ->whereNull('outcome')
            ->latest('started_at')
            ->first();
        $graceEnds = $timer === null ? null : CarbonImmutable::instance($timer->expiresAt());

        return [
            'stops' => $rows,
            'endingEarly' => EndingEarly::for($session),
            'nextStop' => $next === null ? null : [
                'id' => (string) $next->getKey(),
                'label' => $next->label,
                'shortLabel' => ShortLabel::of($next->label, $hints),
                'kind' => $next->kind->value,
                'etaMinutes' => $nextEta === null || ! $live->fromGps ? null : (int) max(0, ceil($now->diffInSeconds($nextEta, absolute: false) / 60)),
                'etaLocal' => RideDayTimes::local($trip, $nextEta),
            ],
            'graceEndsAt' => $graceEnds?->toIso8601String(),
            'graceEndsAtLocal' => RideDayTimes::local($trip, $graceEnds),
        ];
    }
}
