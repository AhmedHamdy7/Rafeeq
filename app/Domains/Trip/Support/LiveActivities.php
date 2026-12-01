<?php

namespace App\Domains\Trip\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Rating\Actions\SubmitRatingAction;
use App\Domains\Trip\Contracts\LiveActivitySender;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Jobs\RefreshLiveActivities;
use App\Domains\Trip\Models\LiveActivity;
use App\Http\Resources\HomeJourney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class LiveActivities
{
    public const string ENDED = 'ended';

    public function __construct(private LiveActivitySender $sender) {}

    public static function queue(string $scheduledTripId): void
    {
        DB::afterCommit(fn () => DriverLiveBar::changed($scheduledTripId));
        RefreshLiveActivities::dispatch($scheduledTripId)->afterCommit();
    }

    public static function endBookingLater(string $bookingId): void
    {
        DB::afterCommit(fn () => app(self::class)->endForBooking($bookingId));
    }

    public static function endTripLater(string $scheduledTripId): void
    {
        DB::afterCommit(fn () => app(self::class)->endForTrip($scheduledTripId));
    }

    public function refreshTrip(string $scheduledTripId): int
    {
        $activities = LiveActivity::query()
            ->whereNull('ended_at')
            ->where(fn ($query) => $query
                ->where('scheduled_trip_id', $scheduledTripId)
                ->orWhereIn('booking_id', Booking::query()->where('scheduled_trip_id', $scheduledTripId)->select('id')))
            ->get();

        if ($activities->isEmpty()) {
            return 0;
        }

        $trip = ScheduledTrip::query()
            ->with(['tripSession', 'commuteSchedule', 'commuteOffer.vehicle', 'commuteOffer.driverProfile.user'])
            ->find($scheduledTripId);

        if ($trip === null) {
            return 0;
        }

        $sent = 0;

        foreach ($activities as $activity) {
            $sent += $this->refresh($activity, $trip) ? 1 : 0;
        }

        return $sent;
    }

    public function refresh(LiveActivity $activity, ScheduledTrip $trip): bool
    {
        [$phase, $eta, $content, $end] = $activity->booking_id !== null
            ? $this->passenger($activity, $trip)
            : $this->driver($trip);

        $now = CarbonImmutable::now();
        $phaseChanged = $phase !== $activity->last_phase;
        $etaChanged = $eta !== null && ($activity->last_eta_minutes === null
            || abs($eta - $activity->last_eta_minutes) >= RideDaySettings::liveActivityMinEtaChangeMinutes());
        $tooSoon = $activity->last_sent_at !== null
            && $activity->last_sent_at->greaterThan($now->subSeconds(RideDaySettings::liveActivityMinIntervalSeconds()));

        if (! $end && (! ($phaseChanged || $etaChanged) || $tooSoon)) {
            return false;
        }

        return $this->deliver($activity, $content, $end, $phase, $eta);
    }

    public function endForBooking(string $bookingId): void
    {
        foreach (LiveActivity::query()->where('booking_id', $bookingId)->whereNull('ended_at')->get() as $activity) {
            $this->deliver($activity, ['phase' => self::ENDED], true, self::ENDED, null);
        }
    }

    public function endForTrip(string $scheduledTripId): void
    {
        foreach (LiveActivity::query()->where('scheduled_trip_id', $scheduledTripId)->whereNull('ended_at')->get() as $activity) {
            $this->deliver($activity, ['phase' => self::ENDED], true, self::ENDED, null);
        }
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function deliver(LiveActivity $activity, array $content, bool $end, string $phase, ?int $eta): bool
    {
        try {
            $this->sender->send($activity, $content, $end);
        } catch (Throwable $error) {
            report($error);

            return false;
        }

        $activity->forceFill([
            'last_phase' => $phase,
            'last_eta_minutes' => $eta,
            'last_sent_at' => now(),
            'ended_at' => $end ? now() : null,
        ])->save();

        return true;
    }

    /**
     * @return array{0: string, 1: int|null, 2: array<string, mixed>, 3: bool}
     */
    private function passenger(LiveActivity $activity, ScheduledTrip $trip): array
    {
        $booking = Booking::query()->with(['seatRequest', 'attendance', 'commuteGroup'])->find($activity->booking_id);

        if ($booking === null || $booking->status !== BookingStatus::Confirmed) {
            return [self::ENDED, null, ['phase' => self::ENDED], true];
        }

        $booking->setRelation('scheduledTrip', $trip);
        $journey = HomeJourney::for($booking, app(SubmitRatingAction::class), (string) $booking->passenger_user_id);
        $phase = $journey->phase();
        $live = $journey->live();
        $etaAt = $live['pickupEtaAt'] ?? $live['arrivalEtaAt'] ?? null;
        $eta = $etaAt === null ? null : (int) max(0, ceil(CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($etaAt), absolute: false) / 60));
        $pickup = $journey->pickup(null, null);
        $vehicle = $trip->commuteOffer?->vehicle;

        return [$phase, $eta, [
            'phase' => $phase,
            'driverFirstName' => $trip->commuteOffer?->driverProfile?->user?->public_first_name,
            'etaMinutes' => $eta,
            'pickupLocal' => $pickup['local'],
            'pickupLabel' => $booking->pickup_label,
            'walkMinutes' => $pickup['walkMinutes'],
            'progressPercent' => $live['progressPercent'] ?? null,
            'vehicle' => [
                'make' => $vehicle?->make,
                'model' => $vehicle?->model,
                'colour' => $vehicle?->colour,
                'plateNumber' => PlateDay::shows($booking->status, $trip, (string) $booking->getKey()) ? $vehicle?->plate_number : null,
            ],
        ], false];
    }

    /**
     * @return array{0: string, 1: int|null, 2: array<string, mixed>, 3: bool}
     */
    private function driver(ScheduledTrip $trip): array
    {
        $session = $trip->tripSession;

        if ($session !== null && $session->current_status->isTerminal()) {
            return [self::ENDED, null, ['phase' => self::ENDED], true];
        }

        $view = $session === null
            ? ['stops' => [], 'nextStop' => null]
            : DriveView::for($session->setRelation('scheduledTrip', $trip));

        $next = $view['nextStop'];
        $nextRider = $next === null ? null : Booking::query()
            ->whereIn('id', collect($view['stops'])->where('id', $next['id'])->pluck('bookingId')->filter())
            ->with('passenger')
            ->first()?->passenger?->public_first_name;
        $phase = $session?->current_status->value ?? 'scheduled';
        $onBoard = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->whereHas('attendance', fn ($query) => $query
                ->whereIn('status', [AttendanceStatus::Present->value, AttendanceStatus::Late->value])
                ->whereNotNull('checked_in_at')
                ->whereNull('checked_out_at'))
            ->with('passenger')
            ->get()
            ->map(fn (Booking $booking): ?string => $booking->passenger?->public_first_name)
            ->filter()
            ->values()
            ->all();

        return [$phase, $next['etaMinutes'] ?? null, [
            'phase' => $phase,
            'nextStop' => $next === null ? null : [
                'label' => $next['label'],
                'shortLabel' => $next['shortLabel'],
                'etaMinutes' => $next['etaMinutes'],
                'plannedLocal' => collect($view['stops'])->firstWhere('id', $next['id'])['plannedLocal'] ?? null,
            ],
            'nextRiderFirstName' => $nextRider,
            'onBoard' => $onBoard,
            'stops' => array_map(fn (array $stop): array => [
                'label' => $stop['label'],
                'shortLabel' => $stop['shortLabel'],
                'plannedLocal' => $stop['plannedLocal'],
                'done' => $stop['done'],
            ], $view['stops']),
        ], false];
    }
}
