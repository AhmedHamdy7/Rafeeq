<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Jobs\RefreshRouteImpacts;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\ScheduleLock;
use App\Domains\Geo\Exceptions\RouteUnmeasurable;
use App\Domains\Geo\Support\RouteLookups;
use App\Http\Resources\SeatRequestResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

final readonly class StoredRouteImpact
{
    private const int MAX_AGE_HOURS = 24;

    private const array REQUEST_INPUTS = [
        'kind', 'commitment', 'scheduled_trip_id', 'requested_days_mask', 'dates',
        'requested_pickup_lat', 'requested_pickup_lng', 'requested_pickup_label',
        'requested_dropoff_lat', 'requested_dropoff_lng', 'requested_dropoff_label',
    ];

    private const array DAY_INPUTS = ['departure_at', 'promised_arrival_at', 'promised_departure_at', 'status'];

    private const array KEYS = [
        'tripId', 'tripDate', 'addedMinutes', 'addedMetres', 'maxDetourMinutes', 'withinLimit', 'tier',
        'extraMinutes', 'promisedArrivalLocal', 'projectedArrivalLocal', 'canAccept', 'blockReason',
    ];

    public function __construct(private RequestRouteImpact $impact) {}

    public static function register(): void
    {
        SeatRequest::saved(function (SeatRequest $request): void {
            if ($request->status === SeatRequestStatus::Pending
                && ($request->wasRecentlyCreated
                    || $request->wasChanged(self::REQUEST_INPUTS)
                    || ($request->wasChanged('status') && ! self::isFresh($request)))) {
                self::queue((string) $request->commute_offer_id);
            }

            if ($request->wasRecentlyCreated && $request->status === SeatRequestStatus::Pending) {
                self::measureAfterResponse((string) $request->getKey());
            }
        });

        ScheduledTrip::saved(function (ScheduledTrip $trip): void {
            if ($trip->wasChanged(self::DAY_INPUTS)) {
                self::queue((string) $trip->commute_offer_id);
            }
        });

        CommuteLocation::saved(fn (CommuteLocation $location) => self::queue((string) $location->commute_offer_id));
        CommuteLocation::deleted(fn (CommuteLocation $location) => self::queue((string) $location->commute_offer_id));
    }

    public static function queue(string $commuteOfferId): void
    {
        DB::afterCommit(function () use ($commuteOfferId): void {
            SeatRequest::query()
                ->where('commute_offer_id', $commuteOfferId)
                ->where(fn (Builder $query) => $query->where('status', SeatRequestStatus::Pending)->orWhereNotNull('route_impact_due_at'))
                ->toBase()
                ->update(['route_impact_due_at' => null, 'route_impact_revision' => DB::raw('route_impact_revision + 1')]);

            RefreshRouteImpacts::dispatch($commuteOfferId);
        });
    }

    public static function measureAfterResponse(string $seatRequestId): void
    {
        DB::afterCommit(fn () => defer(fn () => app(self::class)->refreshOne($seatRequestId)));
    }

    public static function queueForDay(string $scheduledTripId): void
    {
        DB::afterCommit(function () use ($scheduledTripId): void {
            $commuteId = ScheduledTrip::query()->whereKey($scheduledTripId)->value('commute_offer_id');

            if ($commuteId !== null) {
                self::queue((string) $commuteId);
            }
        });
    }

    public static function isFresh(SeatRequest $request): bool
    {
        return $request->route_impact_due_at?->isFuture() === true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function stored(SeatRequest $request): ?array
    {
        $stored = $request->route_impact;

        if (! is_array($stored)) {
            return null;
        }

        $impact = [];

        foreach (self::KEYS as $key) {
            $impact[$key] = $stored[$key] ?? null;
        }

        return $impact;
    }

    public function refresh(string $commuteOfferId): void
    {
        $requests = SeatRequest::query()
            ->where('commute_offer_id', $commuteOfferId)
            ->where('status', SeatRequestStatus::Pending)
            ->with(self::relations())
            ->orderBy('id')
            ->get();

        app(RouteLookups::class)->measuring(function () use ($requests): void {
            foreach ($requests as $request) {
                $this->store($request);
            }
        });
    }

    public function refreshOne(string $seatRequestId): void
    {
        $request = SeatRequest::query()
            ->whereKey($seatRequestId)
            ->where('status', SeatRequestStatus::Pending)
            ->with(self::relations())
            ->first();

        if ($request !== null && ! self::isFresh($request)) {
            app(RouteLookups::class)->measuring(fn () => $this->store($request));
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function relations(): array
    {
        return ['scheduledTrip.commuteOffer.locations', 'commuteOffer.locations', 'commuteOffer.scheduledTrips' => SeatRequestResource::driverRelations()['commuteOffer.scheduledTrips']];
    }

    private function store(SeatRequest $request): void
    {
        $row = fn () => SeatRequest::query()->whereKey($request->getKey())->toBase();

        $row()->increment('route_impact_revision');
        $revision = (int) $row()->value('route_impact_revision');

        $day = (new SeatRequestResource($request))->dayInView();

        try {
            $impact = $this->impact->for($request, $day);
        } catch (RouteUnmeasurable) {
            return;
        }

        $written = $row()->where('route_impact_revision', $revision)->update([
            'route_impact' => $impact === null ? null : json_encode($impact),
            'route_impact_due_at' => $this->dueAt($request, $day),
        ]);

        if ($written === 1 && self::stored($request) != $impact) {
            CardChanges::of((string) $request->commuteOffer->driver_profile_id, CardKind::SeatRequest, (string) $request->getKey())->flush();
        }
    }

    private function dueAt(SeatRequest $request, ?ScheduledTrip $day): CarbonImmutable
    {
        $due = CarbonImmutable::now()->addHours(self::MAX_AGE_HOURS);

        foreach ([$day, ...$request->commuteOffer->scheduledTrips] as $trip) {
            if ($trip?->departure_at === null) {
                continue;
            }

            foreach ([ScheduleLock::lockedFrom($trip), CarbonImmutable::instance($trip->departure_at)] as $moment) {
                if ($moment !== null && $moment->isFuture() && $moment->lt($due)) {
                    $due = $moment;
                }
            }
        }

        return $due;
    }
}
