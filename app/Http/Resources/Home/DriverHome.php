<?php

namespace App\Http\Resources\Home;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Enums\SwitchReason;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Booking\Support\WaitlistEligibility;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\Support\DriveCardState;
use App\Domains\Card\Support\DriverHomeCards;
use App\Domains\Card\Support\HomePriority;
use App\Domains\Card\Support\NextBoundary;
use App\Domains\Card\Support\UserState;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteSnapshot;
use App\Domains\Commute\Support\ComputedDeparture;
use App\Domains\Commute\Support\DriverPause;
use App\Domains\Commute\Support\PricingSettings;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Support\DriverChecklist;
use App\Domains\Driver\Support\DriverDrives;
use App\Domains\Driver\Support\DriverPapers;
use App\Domains\Driver\Support\DriverWeekRiders;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Identity\Enums\AccountStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Support\PersonSnapshot;
use App\Domains\Matching\Support\RoadDemand;
use App\Domains\Matching\Support\TripsRidersNeed;
use App\Domains\Notification\Enums\NotificationChannel;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtSettings;
use App\Domains\Payment\Support\DebtStanding;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ReadConnection;
use App\Domains\Trip\Actions\StartTripAction;
use App\Domains\Trip\Support\DriverLiveBar;
use App\Domains\Trip\Support\TripPlan;
use App\Domains\Verification\Support\VerificationCentre;
use App\Http\Resources\DriverRequestRows;
use App\Http\Resources\DriverRun;
use App\Http\Resources\JourneyCard;
use App\Http\Resources\LinkedDay;
use App\Http\Resources\LinkedRiders;
use App\Http\Resources\PersonSummary;
use App\Http\Resources\SeatRequestResource;
use App\Http\Resources\SuspensionSummary;
use App\Http\Resources\TripTimes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final readonly class DriverHome
{
    private const int PENDING_REQUESTS = 5;

    private const int DRIVER_NOTICES = 5;

    private const int DRIVER_NOTICE_HOURS = 24;

    private const int LEAVE_BY_HORIZON_MINUTES = 180;

    private const int LEAVE_BY_TTL_SECONDS = 300;

    private const int REQUEST_ROWS_TTL_SECONDS = 60;

    private const int NEEDS_YOU_SHOWN = 2;

    private const array NEEDS_YOU = [
        DriverCardReason::PaperExpired,
        DriverCardReason::FeeOverdue,
        DriverCardReason::RequestNew,
        DriverCardReason::PhotoRetake,
        DriverCardReason::FeeDue,
        DriverCardReason::PaperEnding,
    ];

    private const array CANT_COME_CODES = [null, 'passenger_cancelled', 'absence_planned', 'declared_away'];

    private const array LIVE = [ScheduledTripStatus::Preparing, ScheduledTripStatus::EnRoute, ScheduledTripStatus::InProgress];

    public function __construct(
        private ComputedDeparture $departures,
        private StartTripAction $start,
        private DriverRequestRows $driverRows,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(Request $request, NextBoundary $boundary): array
    {
        $user = $request->user();
        $userId = (string) $user->id;
        $profile = DriverProfile::query()->whereKey($userId)->first();

        if ($profile === null) {
            return $this->noProfile($request, $user, $boundary);
        }

        $commutes = CommuteOffer::query()
            ->where('driver_profile_id', $userId)
            ->where('status', '!=', CommuteOfferStatus::Archived->value)
            ->orderBy('id')
            ->get(['id', 'status', 'direction', 'return_of_commute_id', 'intake', 'operation', 'operation_reason', 'paused_from', 'paused_at']);
        $ids = $commutes->pluck('id')->map(fn ($id): string => (string) $id)->all();

        $verification = DriverChecklist::cachedSummary($user, $profile);
        $trips = $this->candidateTrips($ids, $commutes);
        $trip = $this->chooseRun($trips);
        $scalars = $this->scalars($userId, $ids, $trip);
        $waiting = $trip === null ? collect() : $this->waitingFor($trip);
        $nextRun = $trip === null ? null : $this->nextRun($request, $trip, $trips, $commutes, $waiting);
        LinkedRiders::remember($this->links($commutes));
        $pending = $this->pendingRequests($request, $ids, $scalars['pending']);
        $standing = DebtStanding::of($userId, DebtSide::Driver);
        $candidates = DriverHomeCards::candidates($userId, $nextRun, $pending, $verification, $boundary, $commutes, $standing);
        $held = $commutes->filter(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::Active
            && ($commute->operation !== CommuteOperation::Running || $commute->intake === CommuteIntake::PausedForPause))->values();

        return [
            'greetingName' => $user->public_first_name,
            'suspension' => $user->account_status === AccountStatus::Suspended ? SuspensionSummary::forMember($user) : null,
            'verification' => $verification,
            'upNext' => $this->upNext($request, $candidates, $commutes, $standing, $verification, $nextRun),
            'needsYouCount' => count(array_filter($candidates, fn (HomeCandidate $candidate): bool => $candidate->card->needsYou())),
            'drive' => $this->drive($candidates, $commutes, $nextRun),
            'needsYou' => $this->needsYou($request, $candidates, $pending, $commutes, $standing, $verification, $nextRun),
            'expiredRun' => $this->expiredRun($trips),
            'nextRun' => $nextRun,
            'notices' => $this->notices($request, $ids),
            'pendingRequests' => $pending,
            'waitlist' => ['count' => $scalars['waiting']],
            'pausedCommutes' => $held->where('operation', '!=', CommuteOperation::Running)->count(),
            'pause' => DriverPause::summary($held),
            'pausedCommuteReasons' => $held
                ->filter(fn (CommuteOffer $commute): bool => $commute->operation !== CommuteOperation::Running)
                ->map(fn (CommuteOffer $commute): string => (string) ($commute->operation_reason?->value ?? $commute->operation->value))
                ->unique()->sort()->values()->all(),
            'unreadNotifications' => $scalars['unread'],
            'stats' => [
                'onTimeRate' => $profile->on_time_rate === null ? null : (float) $profile->on_time_rate,
                'completedTrips' => $profile->completed_trips_count,
            ],
            'tripsRidersNeedCount' => $scalars['ridersNeed'],
            'commission' => ['percent' => PricingSettings::commissionRatePercent(), 'minPiastres' => PricingSettings::minCommissionPiastres()],
            'isVerified' => ($verification['overall'] ?? null) === 'verified',
            'ridersNearYou' => $commutes->isEmpty() ? $this->ridersNearYou((string) $user->id) : [],
            'badges' => [
                'drives' => $pending['count'],
                'drivesMoneyDot' => $standing->isBlocked() || $standing->owedPiastres() > 0,
                'profileDot' => in_array($verification['overall'] ?? null, ['expiring', 'renewal_required'], true),
            ],
        ];
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array<string, string|null>
     */
    private function links(Collection $commutes): array
    {
        $links = [];

        foreach ($commutes as $commute) {
            $links[(string) $commute->id] = $commute->isReturn()
                ? ($commute->return_of_commute_id === null ? null : (string) $commute->return_of_commute_id)
                : $commutes->first(fn (CommuteOffer $candidate): bool => (string) $candidate->return_of_commute_id === (string) $commute->id
                    && $candidate->status === CommuteOfferStatus::Active)?->id;
        }

        return $links;
    }

    /**
     * @return array<string, mixed>
     */
    private function noProfile(Request $request, User $user, NextBoundary $boundary): array
    {
        $verification = VerificationCentre::appliesTo($user) ? DriverChecklist::summary($user) : null;
        $standing = DebtStanding::of((string) $user->id, DebtSide::Driver);
        $candidates = $verification === null ? [] : DriverHomeCards::candidates((string) $user->id, null, [], $verification, $boundary, [], $standing);

        return [
            'greetingName' => $user->public_first_name,
            'suspension' => $user->account_status === AccountStatus::Suspended ? SuspensionSummary::forMember($user) : null,
            'verification' => $verification,
            'upNext' => $this->upNext($request, $candidates, collect(), $standing, $verification ?? []),
            'needsYouCount' => count(array_filter($candidates, fn (HomeCandidate $candidate): bool => $candidate->card->needsYou())),
            'drive' => null,
            'needsYou' => $this->needsYou($request, $candidates, ['count' => 0, 'items' => []], collect(), $standing, $verification ?? [], null),
            'expiredRun' => null,
            'nextRun' => null,
            'notices' => [],
            'pendingRequests' => ['count' => 0, 'items' => []],
            'waitlist' => ['count' => 0],
            'pausedCommutes' => 0,
            'pause' => null,
            'pausedCommuteReasons' => [],
            'unreadNotifications' => $this->scalars((string) $user->id, [], null)['unread'],
            'stats' => ['onTimeRate' => null, 'completedTrips' => 0],
            'tripsRidersNeedCount' => $this->scalars((string) $user->id, [], null)['ridersNeed'],
            'commission' => ['percent' => PricingSettings::commissionRatePercent(), 'minPiastres' => PricingSettings::minCommissionPiastres()],
            'isVerified' => false,
            'ridersNearYou' => $this->ridersNearYou((string) $user->id),
            'badges' => ['drives' => 0, 'drivesMoneyDot' => false, 'profileDot' => false],
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array{unread: int, pending: int, waiting: int, ridersNeed: int}
     */
    private function scalars(string $userId, array $ids, ?ScheduledTrip $trip): array
    {
        $in = $ids === [] ? "''" : implode(',', array_fill(0, count($ids), '?'));
        $live = array_map(fn (SeatRequestStatus $status): string => $status->value, [SeatRequestStatus::Waitlisted]);

        $row = DB::connection(ReadConnection::NAME)->selectOne(
            'select (select count(*) from notifications where user_id = ? and channel = ? and read_at is null and dismissed_at is null) as unread, '
            ."(select count(*) from seat_requests where commute_offer_id in ({$in}) and status = ?) as pending, "
            ."(select count(distinct passenger_user_id) from seat_requests where commute_offer_id in ({$in}) and status = ?) as waiting, "
            .'(select count(*) from demand_trips) as riders_need',
            [$userId, NotificationChannel::InApp->value, ...$ids, SeatRequestStatus::Pending->value, ...$ids, $live[0]],
        );

        return [
            'unread' => (int) ($row->unread ?? 0),
            'pending' => (int) ($row->pending ?? 0),
            'waiting' => (int) ($row->waiting ?? 0),
            'ridersNeed' => (int) ($row->riders_need ?? 0),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return Collection<int, ScheduledTrip>
     */
    private function candidateTrips(array $ids, Collection $commutes): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $driving = $commutes
            ->filter(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::Active && $commute->operation === CommuteOperation::Running)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $trips = ScheduledTrip::query()
            ->whereIn('commute_offer_id', $ids)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $current) => $current
                    ->where(fn (Builder $inner) => $inner->where('departure_at', '>=', now())->orWhereIn('status', self::LIVE))
                    ->whereNotIn('status', [ScheduledTripStatus::Completed, ScheduledTripStatus::Cancelled]))
                ->orWhere(fn (Builder $late) => $late
                    ->where('status', ScheduledTripStatus::Scheduled)
                    ->where('departure_at', '<', now())
                    ->where('departure_at', '>=', now()->subDay()))
                ->orWhere(fn (Builder $expired) => $expired
                    ->where('status', ScheduledTripStatus::Expired)
                    ->where('expired_at', '>=', now()->subDay())))
            ->where(fn (Builder $query) => $query
                ->where('status', '!=', ScheduledTripStatus::Scheduled)
                ->orWhereIn('commute_offer_id', $driving === [] ? [''] : $driving))
            ->addSelect(['scheduled_trips.*', 'group_id' => CommuteGroup::query()->select('id')->whereColumn('commute_offer_id', 'scheduled_trips.commute_offer_id')->limit(1)])
            ->orderBy('departure_at')
            ->orderBy('id')
            ->with('tripSession')
            ->limit(15)
            ->get();

        $offers = CommuteSnapshot::many($trips->pluck('commute_offer_id')->map(fn ($id): string => (string) $id));

        foreach ($trips as $trip) {
            $offer = $offers->get((string) $trip->commute_offer_id);
            $trip->setRelation('commuteOffer', $offer);
            $trip->setRelation('commuteSchedule', $offer?->schedule);
        }

        return $trips;
    }

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     */
    private function chooseRun(Collection $trips): ?ScheduledTrip
    {
        return $trips->first(fn (ScheduledTrip $candidate): bool => $candidate->status !== ScheduledTripStatus::Expired && ($candidate->status !== ScheduledTripStatus::Scheduled
            || $candidate->departure_at->isFuture()
            || $candidate->departure_local->isSameDay(Carbon::now($candidate->commuteSchedule?->timezone ?? config('app.timezone')))));
    }

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @return array<string, mixed>|null
     */
    private function expiredRun(Collection $trips): ?array
    {
        $trip = $trips
            ->filter(fn (ScheduledTrip $candidate): bool => $candidate->status === ScheduledTripStatus::Expired)
            ->sortByDesc(fn (ScheduledTrip $candidate): string => $candidate->expired_at?->format('Y-m-d H:i:s').'|'.$candidate->id)
            ->first(fn (ScheduledTrip $candidate): bool => DriverRun::expiredToday($candidate));

        return $trip === null ? null : DriverRun::expired($trip);
    }

    /**
     * @return Collection<int, SeatRequest>
     */
    private function waitingFor(ScheduledTrip $trip): Collection
    {
        $requests = SeatRequest::query()
            ->where('commute_offer_id', $trip->commute_offer_id)
            ->where('status', SeatRequestStatus::Waitlisted)
            ->select('seat_requests.*')
            ->selectSub(DB::table('waitlist_entries')
                ->whereColumn('waitlist_entries.seat_request_id', 'seat_requests.id')
                ->selectRaw("json_arrayagg(json_object('id', id, 'seat_request_id', seat_request_id, 'commute_offer_id', commute_offer_id, 'weekday', weekday, 'joined_at', joined_at))"), 'entries_json')
            ->get();

        foreach ($requests as $request) {
            $entries = json_decode((string) $request->getAttribute('entries_json'), true);
            $request->setRelation('waitlistEntries', WaitlistEntry::hydrate(is_array($entries) ? $entries : []));
        }

        return $requests;
    }

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @param  Collection<int, CommuteOffer>  $commutes
     * @param  Collection<int, SeatRequest>  $waiting
     * @return array<string, mixed>
     */
    private function nextRun(Request $request, ScheduledTrip $trip, Collection $trips, Collection $commutes, Collection $waiting): array
    {
        $trip->load(['bookings' => fn ($query) => $query
            ->leftJoin('seat_requests', 'seat_requests.id', '=', 'bookings.seat_request_id')
            ->select('bookings.*', 'seat_requests.commitment as request_commitment', 'seat_requests.requested_days_mask as request_days_mask')]);

        $offer = $trip->commuteOffer;
        $confirmed = $trip->bookings->filter(fn (Booking $booking): bool => in_array($booking->status, [BookingStatus::Pending, BookingStatus::Confirmed], true))->values();
        $date = $trip->trip_date->toDateString();
        $cantCome = $trip->bookings->filter(fn (Booking $booking): bool => $booking->status === BookingStatus::CancelledByPassenger
            && in_array($booking->cancel_code, self::CANT_COME_CODES, true))->values();
        $people = PersonSnapshot::many($confirmed->concat($cantCome)->pluck('passenger_user_id')->map(fn ($id): string => (string) $id));

        return [
            'commuteId' => $offer->id,
            'tripId' => $trip->id,
            'groupId' => $trip->getAttribute('group_id'),
            'status' => strtoupper($trip->status->value),
            'phase' => DriverRun::phase($trip),
            ...JourneyCard::route($offer),
            ...JourneyCard::timing($trip),
            ...DriverRun::promise($trip),
            ...DriverRun::started($trip),
            ...DriverRun::startWindow($trip, $this->canStart($request->user(), $trip)),
            'startDeadlines' => DriverRun::startDeadlines($trip),
            'linkedCommute' => $this->linkedDay($trip, $trips, $commutes),
            'leaveBy' => $this->leaveBy($trip),
            'attendance' => JourneyCard::attendance($trip),
            'seatsTotal' => $trip->seats_total,
            'seatsTaken' => $trip->seats_taken,
            'seatsOpen' => (int) max(0, $trip->seats_total - $trip->seats_taken),
            'waitlistCount' => $waiting
                ->filter(fn (SeatRequest $seatRequest): bool => WaitlistEligibility::isWaitingFor($seatRequest, $trip))
                ->unique('passenger_user_id')
                ->count(),
            'card' => DriveCardState::forDriver($trip->status, $date === CarbonImmutable::now('Africa/Cairo')->toDateString(), $trip->updated_at)->toArray(),
            ...$this->liveProgress($trip),
            'cantCome' => $cantCome->map(fn (Booking $booking): array => [
                'bookingId' => (string) $booking->id,
                'firstName' => $people->get((string) $booking->passenger_user_id)?->public_first_name,
                'pickupLabel' => $booking->pickup_label,
            ])->all(),
            'collectPiastres' => (int) $confirmed->sum('price_snapshot_piastres'),
            'keepPiastres' => (int) $confirmed->sum('driver_amount_snapshot_piastres'),
            'passengers' => $confirmed->map(function (Booking $booking) use ($request, $people): array {
                $point = $booking->pickup_point;

                return [
                    'bookingId' => $booking->id,
                    'person' => PersonSummary::for($people->get((string) $booking->passenger_user_id), $request->user()),
                    'commitment' => SeatRequestCommitment::tryFrom((string) $booking->getAttribute('request_commitment'))?->value,
                    'requestedDaysMask' => $booking->getAttribute('request_days_mask') === null ? null : (int) $booking->getAttribute('request_days_mask'),
                    'seatsReserved' => $booking->seats_reserved,
                    'pickup' => $point === null ? null : ['lat' => (float) $point->lat, 'lng' => (float) $point->lng],
                    'attendanceStatus' => $booking->attendance_answer?->value,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array<string, mixed>|null
     */
    private function completedAtLocal(?ScheduledTrip $day): ?string
    {
        if ($day?->status !== ScheduledTripStatus::Completed) {
            return null;
        }

        $completed = $day->tripSession()->value('completed_at');

        return $completed === null ? null : CarbonImmutable::parse((string) $completed, 'UTC')->setTimezone('Africa/Cairo')->format('Y-m-d H:i:s');
    }

    private function linkedDay(ScheduledTrip $trip, Collection $trips, Collection $commutes): ?array
    {
        $offer = $commutes->firstWhere('id', $trip->commute_offer_id);

        if ($offer === null) {
            return LinkedDay::for($trip);
        }

        $linked = $offer->isReturn()
            ? $commutes->first(fn (CommuteOffer $candidate): bool => (string) $candidate->id === (string) $offer->return_of_commute_id)
            : $commutes
                ->filter(fn (CommuteOffer $candidate): bool => (string) $candidate->return_of_commute_id === (string) $offer->id
                    && in_array($candidate->status, [CommuteOfferStatus::Draft, CommuteOfferStatus::AwaitingVerification, CommuteOfferStatus::Active], true))
                ->last();

        if ($linked === null) {
            return null;
        }

        $date = $trip->trip_date->toDateString();
        $day = $trips->first(fn (ScheduledTrip $candidate): bool => (string) $candidate->commute_offer_id === (string) $linked->id
            && $candidate->trip_date->toDateString() === $date
            && ! in_array($candidate->status, [ScheduledTripStatus::Cancelled, ScheduledTripStatus::Expired], true))
            ?? ScheduledTrip::query()
                ->where('commute_offer_id', $linked->id)
                ->where('trip_date', $date)
                ->whereNotIn('status', [ScheduledTripStatus::Cancelled->value, ScheduledTripStatus::Expired->value])
                ->orderBy('departure_at')
                ->first();

        return [
            'id' => (string) $linked->id,
            'direction' => $linked->direction->value,
            'status' => strtoupper($linked->status->value),
            'tripId' => $day === null ? null : (string) $day->getKey(),
            'departureLocal' => $day?->departure_local?->format('Y-m-d H:i:s'),
            'promisedArrivalLocal' => $day === null ? null : TripTimes::local($day, $day->promised_arrival_at),
            'estimatedArrivalLocal' => $day === null ? null : TripTimes::local($day, TripTimes::estimatedArrival($day)),
            'completedAtLocal' => $this->completedAtLocal($day),
        ];
    }

    private function canStart(User $user, ScheduledTrip $trip): bool
    {
        if ($user->account_status === AccountStatus::Suspended) {
            return false;
        }

        try {
            $this->start->assertMayStart($trip);

            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * @return array{at: string, local: string, lateWarning: bool}|null
     */
    private function leaveBy(ScheduledTrip $trip): ?array
    {
        if ($trip->status !== ScheduledTripStatus::Scheduled
            || $trip->departure_at === null
            || $trip->departure_at->isPast()
            || now()->diffInMinutes($trip->departure_at) > self::LEAVE_BY_HORIZON_MINUTES) {
            return null;
        }

        $at = Cache::remember(
            "driver-home:leave-by:{$trip->getKey()}",
            self::LEAVE_BY_TTL_SECONDS,
            fn (): ?string => $this->departures->forTrip($trip)?->toIso8601String(),
        );

        if ($at === null) {
            return null;
        }

        $leaveBy = CarbonImmutable::parse($at);
        $timezone = $trip->commuteSchedule?->timezone ?? config('app.timezone');

        return [
            'at' => $leaveBy->toIso8601String(),
            'local' => $leaveBy->setTimezone($timezone)->format('Y-m-d H:i:s'),
            'lateWarning' => $leaveBy->lessThan($trip->departure_at),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array{count: int, items: array<int, array<string, mixed>>}
     */
    private function pendingRequests(Request $request, array $ids, int $count): array
    {
        if ($count === 0 || $ids === []) {
            return ['count' => 0, 'items' => []];
        }

        $requests = SeatRequest::query()
            ->whereIn('commute_offer_id', $ids)
            ->where('status', SeatRequestStatus::Pending)
            ->select('seat_requests.*')
            ->selectSub(ScheduledTrip::query()->select('trip_date')->whereColumn('scheduled_trips.id', 'seat_requests.scheduled_trip_id')->limit(1), 'request_trip_date')
            ->oldest('created_at')
            ->orderBy('id')
            ->limit(self::PENDING_REQUESTS)
            ->get();

        $userId = (string) $request->user()->id;
        $listed = $requests->map(fn (SeatRequest $row): string => $row->id.'|'.$row->updated_at?->getTimestamp())->implode(',');
        $key = sprintf('driver-home:requests:%s:%d:%s:%s', $userId, UserState::version($userId), app()->getLocale(), hash('xxh128', $listed));

        return [
            'count' => $count,
            'items' => Cache::remember($key, self::REQUEST_ROWS_TTL_SECONDS, fn (): array => $this->requestRows($request, $requests)),
        ];
    }

    /**
     * @param  EloquentCollection<int, SeatRequest>  $requests
     * @return list<array<string, mixed>>
     */
    private function requestRows(Request $request, EloquentCollection $requests): array
    {
        $requests->load(array_filter(
            SeatRequestResource::driverRelations(),
            fn (mixed $relation): bool => ! is_string($relation) || ! str_starts_with($relation, 'passenger.'),
        ));

        $people = PersonSnapshot::many($requests->pluck('passenger_user_id')->map(fn ($id): string => (string) $id));
        $rows = [];

        foreach ($requests as $seatRequest) {
            $seatRequest->setRelation('passenger', $people->get((string) $seatRequest->passenger_user_id));
            $rows[] = new SeatRequestResource($seatRequest);
        }

        $this->driverRows->savedOrMeasured($rows, quietly: true);

        return array_map(fn (SeatRequestResource $row): array => $row->resolve($request), $rows);
    }

    /**
     * @param  list<string>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function notices(Request $request, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $bookings = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->select('bookings.*')
            ->whereIn('scheduled_trips.commute_offer_id', $ids)
            ->where('scheduled_trips.departure_at', '>=', now())
            ->where('bookings.cancelled_at', '>=', now()->subHours(self::DRIVER_NOTICE_HOURS))
            ->where(fn (Builder $query) => $query
                ->where('bookings.status', BookingStatus::CancelledByPassenger)
                ->orWhere(fn (Builder $exit) => $exit
                    ->where('bookings.status', BookingStatus::ExitedDueToDriverDelay)
                    ->where(fn (Builder $reason) => $reason
                        ->whereNull('bookings.cancelled_reason')
                        ->orWhere('bookings.cancelled_reason', '!=', 'trip_expired')))
                ->orWhere(fn (Builder $switch) => $switch
                    ->where('bookings.status', BookingStatus::CancelledByDriver)
                    ->where('bookings.cancelled_reason', SwitchReason::DriverDelay->value)))
            ->with('scheduledTrip')
            ->orderByDesc('bookings.cancelled_at')
            ->orderByDesc('bookings.id')
            ->limit(self::DRIVER_NOTICES)
            ->get();

        if ($bookings->isEmpty()) {
            return [];
        }

        $switches = [SwitchReason::Voluntary->value, SwitchReason::DriverDelay->value];
        $people = PersonSnapshot::many($bookings->pluck('passenger_user_id')->map(fn ($id): string => (string) $id));
        $rejoined = SeatRequest::query()
            ->whereIn('passenger_user_id', $bookings->pluck('passenger_user_id')->all())
            ->whereIn('commute_offer_id', $bookings->pluck('scheduledTrip.commute_offer_id')->all())
            ->where('status', SeatRequestStatus::Waitlisted)
            ->get(['passenger_user_id', 'commute_offer_id', 'scheduled_trip_id']);

        $notices = [];

        foreach ($bookings as $booking) {
            $trip = $booking->scheduledTrip;
            $switched = in_array($booking->cancelled_reason, $switches, true);

            $notices[] = [
                'kind' => $switched ? 'passenger_switched' : 'seat_opened',
                'rejoinedWaitlist' => $switched && $rejoined->contains(
                    fn (SeatRequest $seatRequest): bool => $seatRequest->passenger_user_id === $booking->passenger_user_id
                        && $seatRequest->commute_offer_id === $trip->commute_offer_id
                        && ($seatRequest->scheduled_trip_id === null || $seatRequest->scheduled_trip_id === $trip->id),
                ),
                'bookingId' => $booking->id,
                'tripId' => $trip->id,
                'commuteId' => $trip->commute_offer_id,
                'person' => PersonSummary::for($people->get((string) $booking->passenger_user_id), $request->user()),
                'seatsReleased' => $booking->seats_reserved,
                'seatsOpen' => (int) max(0, $trip->seats_total - $trip->seats_taken),
                'departureAt' => $trip->departure_at->toIso8601String(),
                'departureLocal' => $trip->departure_local->format('Y-m-d H:i:s'),
                ...TripTimes::fields($trip),
                'at' => $booking->cancelled_at->toIso8601String(),
            ];
        }

        return $notices;
    }

    /**
     * @param  list<HomeCandidate>  $candidates
     * @param  Collection<int, CommuteOffer>  $commutes
     * @param  array<string, mixed>  $verification
     * @return array<string, mixed>|null
     */
    private function upNext(Request $request, array $candidates, Collection $commutes, DebtStanding $standing, array $verification, ?array $nextRun = null): ?array
    {
        $pick = HomePriority::forDriver($candidates);

        if ($pick === null) {
            return null;
        }

        $details = $this->details($request, $pick->homeCard->card->reason, $commutes, $standing, $verification, $nextRun);

        return $pick->toArray(['details' => $details === [] ? null : $details]);
    }

    /**
     * @param  list<HomeCandidate>  $candidates
     * @param  Collection<int, CommuteOffer>  $commutes
     * @param  array<string, mixed>|null  $nextRun
     * @return array<string, mixed>|null
     */
    private function drive(array $candidates, Collection $commutes, ?array $nextRun): ?array
    {
        $live = collect($candidates)->first(fn (HomeCandidate $candidate): bool => in_array($candidate->card->reason, [DriverCardReason::DriveLive, DriverCardReason::DriveToday], true));

        if ($live === null && ($stopped = $commutes->first(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::Active && $commute->operation === CommuteOperation::Stopped)) !== null) {
            $stopped->loadMissing('locations');

            return [
                'label' => HomePriority::LABEL_STOPPED,
                'reason' => 'trip_stopped',
                'commuteId' => (string) $stopped->id,
                'tripId' => null,
                'destinationLabel' => JourneyCard::route($stopped)['destinationLabel'],
                'card' => null,
                'stopped' => [
                    'reason' => $stopped->operation_reason?->value,
                    'sinceLocal' => $stopped->paused_at?->setTimezone('Africa/Cairo')->toDateString(),
                    ...JourneyCard::route($stopped),
                ],
            ];
        }

        $drives = [DriverCardReason::DriveLive, DriverCardReason::DriveToday, DriverCardReason::DriveNext, DriverCardReason::TripPausing, DriverCardReason::TripPaused, DriverCardReason::VerificationChecking, DriverCardReason::OpenNoRequest];
        $pick = collect($candidates)
            ->filter(fn (HomeCandidate $candidate): bool => in_array($candidate->card->reason, $drives, true))
            ->sortBy(fn (HomeCandidate $candidate): int => $candidate->card->priority)
            ->first();

        if ($pick === null) {
            return null;
        }

        $isRun = in_array($pick->card->reason, [DriverCardReason::DriveLive, DriverCardReason::DriveToday, DriverCardReason::DriveNext], true);
        $commute = $isRun ? null : $commutes->first(fn (CommuteOffer $commute): bool => (string) $commute->id === $pick->id);
        $commute?->loadMissing('locations');

        return [
            'label' => HomePriority::driverLabel($pick->card->reason),
            'reason' => $pick->card->reason->value,
            'commuteId' => $isRun ? ($nextRun['commuteId'] ?? null) : $pick->id,
            'tripId' => $isRun ? ($nextRun['tripId'] ?? null) : null,
            'destinationLabel' => $isRun ? ($nextRun['destinationLabel'] ?? null) : ($commute === null ? null : JourneyCard::route($commute)['destinationLabel']),
            'card' => $pick->card->toArray(),
            'stopped' => null,
        ];
    }

    /**
     * @param  list<HomeCandidate>  $candidates
     * @param  array{count: int, items: array<int, array<string, mixed>>}  $pending
     * @param  Collection<int, CommuteOffer>  $commutes
     * @param  array<string, mixed>  $verification
     * @param  array<string, mixed>|null  $nextRun
     * @return array{count: int, items: list<array<string, mixed>>}
     */
    private function needsYou(Request $request, array $candidates, array $pending, Collection $commutes, DebtStanding $standing, array $verification, ?array $nextRun): array
    {
        $account = collect($candidates)
            ->filter(fn (HomeCandidate $candidate): bool => $candidate->kind === 'account' && in_array($candidate->card->reason, self::NEEDS_YOU, true))
            ->map(fn (HomeCandidate $candidate): array => [
                'rank' => array_search($candidate->card->reason, self::NEEDS_YOU, true),
                'item' => [
                    'kind' => 'account',
                    'reason' => $candidate->card->reason->value,
                    'id' => $candidate->id,
                    'commuteId' => null,
                    'destinationLabel' => null,
                    'details' => $this->details($request, $candidate->card->reason, $commutes, $standing, $verification, $nextRun) ?: null,
                ],
            ]);
        $requestRank = array_search(DriverCardReason::RequestNew, self::NEEDS_YOU, true);
        $requests = collect($pending['items'])->map(fn (array $row): array => [
            'rank' => $requestRank,
            'item' => [
                'kind' => 'seat_request',
                'reason' => DriverCardReason::RequestNew->value,
                'id' => (string) $row['id'],
                'commuteId' => isset($row['commuteId']) ? (string) $row['commuteId'] : null,
                'destinationLabel' => $row['destinationLabel'] ?? null,
                'details' => ['request' => $row],
            ],
        ]);

        return [
            'count' => $account->count() + (int) $pending['count'],
            'items' => $account->concat($requests)
                ->sortBy('rank', SORT_NUMERIC)
                ->take(self::NEEDS_YOU_SHOWN)
                ->pluck('item')
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @param  array<string, mixed>  $verification
     * @param  array<string, mixed>|null  $nextRun
     * @return array<string, mixed>
     */
    private function details(Request $request, DriverCardReason|PassengerCardReason $reason, Collection $commutes, DebtStanding $standing, array $verification, ?array $nextRun): array
    {
        return match ($reason) {
            DriverCardReason::SetupUnfinished => ['draft' => $this->draftCard((string) $request->user()->id, $commutes)],
            DriverCardReason::VerificationUnfinished, DriverCardReason::PhotoRetake => ['verification' => [
                'done' => (int) ($verification['completed'] ?? 0),
                'of' => (int) ($verification['of'] ?? 0),
                'next' => $verification['actionItem']['key'] ?? null,
                'actionItem' => $verification['actionItem'] ?? null,
                'groups' => $verification['groups'] ?? [],
                'trip' => $this->awaitingTrip($commutes) ?? $this->draftTrip($commutes),
            ]],
            DriverCardReason::VerificationChecking => ['checking' => [
                'expectedHours' => DriverChecklist::EXPECTED_HOURS,
                'demandCount' => $this->demandOnAwaiting($commutes),
                'trip' => $this->awaitingTrip($commutes),
            ]],
            DriverCardReason::FeeDue => ['debt' => [
                'owedPiastres' => $standing->owedPiastres(),
                'dueAt' => $standing->dueAt()->toIso8601String(),
                ...DriverWeekRiders::of((string) $request->user()->id),
            ]],
            DriverCardReason::FeeOverdue => ['debt' => [
                'overduePiastres' => $standing->overduePiastres,
                'wasDueAt' => $standing->dueAt()->toIso8601String(),
                'lateFeePiastres' => $standing->lateFeePiastres,
                'lateFeePercent' => DebtSettings::lateFeePercent(),
                'stopsAt' => $standing->stopsDrivingAt()?->toIso8601String(),
            ]],
            DriverCardReason::DriveNext, DriverCardReason::DriveToday => ['roadDemand' => $this->runRoadDemand($commutes, $nextRun)],
            DriverCardReason::PaperEnding, DriverCardReason::PaperExpired => ['paper' => DriverPapers::endingSoon(DriverPapers::for($request->user(), $request->user()->driverProfile?->vehicles()->where('is_active', true)->with('documents')->first()))],
            DriverCardReason::OpenNoRequest => ['roadDemand' => ($open = $commutes->first(fn (CommuteOffer $commute): bool => $commute->takesRequests())) === null ? null : RoadDemand::for(CommuteOffer::query()->with('locations')->findOrFail($open->id))],
            default => [],
        };
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array<string, mixed>|null
     */
    private function draftCard(string $driverId, Collection $commutes): ?array
    {
        $draft = DriverDrives::draftOf($driverId);

        if ($draft === null) {
            return null;
        }

        $offer = CommuteOffer::query()->with(['locations', 'schedule'])->find($draft['commuteId']);

        return [...$draft, 'demandRiders' => $offer === null ? 0 : RoadDemand::count($offer)];
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @param  array<string, mixed>|null  $nextRun
     * @return array<string, mixed>|null
     */
    /**
     * XH10Driving: the stop line and "Then Rana at Rehab Mall 2 · 7:20 AM", from the drive plan, so
     * Home and the drive screen read the same stops. Empty until the run is under way.
     *
     * @return array{stops: list<array{label: string|null, shortLabel: string|null, done: bool}>, nextRider: array{firstName: string|null, label: string|null, plannedLocal: string|null}|null, live: array{phase: string, nextStop: array{label: string|null, etaMinutes: int|null, plannedLocal: string|null}|null, nextRiders: list<string>, waitingFor: array{firstName: string|null, graceEndsAt: string}|null, inCar: list<string>, onBoard: list<string>, arriveEtaLocal: string|null}|null}
     */
    private function liveProgress(ScheduledTrip $trip): array
    {
        if ($trip->tripSession === null || ! $trip->tripSession->current_status->isUnderway()) {
            return ['stops' => [], 'nextRider' => null, 'live' => null];
        }

        app(NextBoundary::class)->offer(CarbonImmutable::now()->addSeconds(max(1, (int) config('rafeeq.home.etag_live_seconds'))));

        $stops = [];
        $nextRider = null;

        $passedNext = false;

        foreach (TripPlan::for($trip)['stops'] as $stop) {
            $stops[] = [
                'label' => $stop['label'] === null ? null : (string) $stop['label'],
                'shortLabel' => $stop['shortLabel'] === null ? null : (string) $stop['shortLabel'],
                'done' => (bool) $stop['done'],
            ];

            // "Then Rana at …" is the rider AFTER the stop he is driving to now.
            if (! $passedNext) {
                $passedNext = ! $stop['done'] && $stop['kind'] !== 'start';

                continue;
            }

            if ($nextRider === null && $stop['kind'] === 'pickup' && ! $stop['done'] && $stop['riders'] !== []) {
                $nextRider = [
                    'firstName' => $stop['riders'][0]['firstName'] === null ? null : (string) $stop['riders'][0]['firstName'],
                    'label' => $stop['label'] === null ? null : (string) $stop['label'],
                    'plannedLocal' => $stop['plannedLocal'] === null ? null : (string) $stop['plannedLocal'],
                ];
            }
        }

        return ['stops' => $stops, 'nextRider' => $nextRider, 'live' => DriverLiveBar::for($trip)];
    }

    private function runRoadDemand(Collection $commutes, ?array $nextRun): ?array
    {
        $offer = $nextRun === null ? null : $commutes->firstWhere('id', $nextRun['commuteId']);

        if ($offer?->isReturn() === true) {
            $offer = $offer->return_of_commute_id === null ? null : $commutes->firstWhere('id', $offer->return_of_commute_id);
        }

        return $offer === null ? null : RoadDemand::for(CommuteOffer::query()->with('locations')->findOrFail($offer->id));
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array{commuteId: string, originLabel: string|null, destinationLabel: string|null, startDate: string|null}|null
     */
    private function awaitingTrip(Collection $commutes): ?array
    {
        $awaiting = $commutes->first(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::AwaitingVerification && ! $commute->isReturn());

        if ($awaiting === null) {
            return null;
        }

        $offer = CommuteOffer::query()->with(['locations', 'schedule'])->findOrFail($awaiting->id);

        return [
            'commuteId' => (string) $offer->id,
            ...JourneyCard::route($offer),
            'startDate' => $offer->schedule?->start_date?->toDateString(),
            'draft' => false,
        ];
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array<string, mixed>|null
     */
    private function draftTrip(Collection $commutes): ?array
    {
        $draft = $commutes->first(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::Draft && ! $commute->isReturn());

        if ($draft === null) {
            return null;
        }

        $offer = CommuteOffer::query()->with(['locations', 'schedule'])->findOrFail($draft->id);

        return [
            'commuteId' => (string) $offer->id,
            ...JourneyCard::route($offer),
            'startDate' => null,
            'draft' => true,
        ];
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     */
    private function demandOnAwaiting(Collection $commutes): int
    {
        $awaiting = $commutes->first(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::AwaitingVerification);

        return $awaiting === null ? 0 : RoadDemand::count(CommuteOffer::query()->with(['locations', 'schedule'])->findOrFail($awaiting->id));
    }

    /**
     * @return list<array{clusterKey: string, destinationLabel: string|null, riders: int, fromAreaLabel: string|null, arriveByLocal: string, typicalDaysMask: int}>
     */
    private function ridersNearYou(string $userId): array
    {
        $items = [];

        foreach (TripsRidersNeed::page(TripsRidersNeed::homeOf($userId), null, 2)['items'] as $item) {
            $items[] = [
                'clusterKey' => $item['id'],
                'destinationLabel' => $item['destinationLabel'],
                'riders' => $item['riders'],
                'fromAreaLabel' => $item['originLabel'],
                'arriveByLocal' => $item['going']['arriveByLocal'],
                'typicalDaysMask' => $item['daysMask'],
            ];
        }

        return $items;
    }
}
