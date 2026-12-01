<?php

namespace App\Http\Resources\Home;

use App\Domains\Booking\Enums\AttendanceAnswer;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\CancellationBatch;
use App\Domains\Card\Support\HomePriority;
use App\Domains\Card\Support\NextBoundary;
use App\Domains\Card\Support\PassengerBookingCard;
use App\Domains\Card\Support\PassengerHomeCards;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteSnapshot;
use App\Domains\Identity\Enums\AccountStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Matching\Actions\SuggestAlternativesAction;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Support\RecentSearches;
use App\Domains\Notification\Enums\NotificationChannel;
use App\Domains\Rating\Actions\SubmitRatingAction;
use App\Domains\Rating\Support\RatingPrompts;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ReadConnection;
use App\Http\Resources\BookingResource;
use App\Http\Resources\HomeJourney;
use App\Http\Resources\JourneyCard;
use App\Http\Resources\PersonSummary;
use App\Http\Resources\SuspensionSummary;
use App\Http\Resources\TripTimes;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class PassengerHome
{
    public const int RECENT_SEARCHES = 5;

    public const int WATCHING = 5;

    private const int UNSEEN_OUTCOME_DAYS = 7;

    private const int RATING_DAYS = 31;

    private const int ALTERNATIVES = 2;

    private const int ALTERNATIVES_TTL_SECONDS = 300;

    private const array LIVE = [ScheduledTripStatus::Preparing, ScheduledTripStatus::EnRoute, ScheduledTripStatus::InProgress];

    public function __construct(
        private SubmitRatingAction $ratings,
        private SuggestAlternativesAction $alternatives,
        private RatingPrompts $prompts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(Request $request, NextBoundary $boundary): array
    {
        $user = $request->user();
        $userId = (string) $user->id;
        ['scalars' => $scalars, 'bookings' => $bookings, 'journey' => $journey, 'demands' => $demands, 'candidates' => $candidates] = $this->load($request, $boundary);

        return [
            'greetingName' => $user->public_first_name,
            'unreadNotifications' => $scalars['unread'],
            'suspension' => $user->account_status === AccountStatus::Suspended ? SuspensionSummary::forMember($user) : null,
            'ratingPrompt' => $this->prompts->for($user),
            'upNext' => HomePriority::forPassenger($candidates)?->toArray(),
            'needsYouCount' => count(array_filter($candidates, fn (HomeCandidate $candidate): bool => $candidate->card->needsYou())),
            'nextJourney' => $journey,
            'canceledTrip' => $this->canceledTrip($bookings, $userId),
            'watching' => [
                'count' => (int) ($demands->first()?->getAttribute('watching_total') ?? 0),
                'items' => $demands->map(fn (CommuteDemand $demand): array => [
                    'demandId' => (string) $demand->id,
                    'originLabel' => $demand->origin_label,
                    'destinationLabel' => $demand->destination_label,
                    'state' => 'watching',
                    'matchCount' => (int) $demand->getAttribute('match_count'),
                ])->values()->all(),
            ],
            'recentSearches' => RecentSearches::rows($request, $user, self::RECENT_SEARCHES, $demands),
        ];
    }

    /**
     * @return array{scalars: array{unread: int, places: Collection<int, UserPlace>}, bookings: Collection<int, Booking>, journey: array<string, mixed>|null, asks: array{requests: list<SeatRequest>, offers: list<SeatRequest>, extra: SeatRequest|null}, demands: Collection<int, CommuteDemand>, candidates: list<HomeCandidate>}
     */
    public function load(Request $request, NextBoundary $boundary): array
    {
        $user = $request->user();
        $userId = (string) $user->id;
        $scalars = $this->scalars($userId);
        $user->setRelation('places', $scalars['places']);

        $bookings = $this->journeyCandidates($user);
        $chosen = $this->choose($bookings, $userId);
        $asks = PassengerHomeCards::asks($userId, $chosen?->seat_request_id);

        if ($chosen !== null) {
            $chosen->setRelation('seatRequest', $asks['extra']);
        }

        [$journey, $journeyCard] = $chosen === null ? [null, null] : $this->journeyCard($request, $chosen);
        $demands = $this->watching($userId);
        $changes = PassengerHomeCards::changes($userId);

        return [
            'scalars' => $scalars,
            'bookings' => $bookings,
            'journey' => $journey,
            'asks' => $asks,
            'demands' => $demands,
            'candidates' => PassengerHomeCards::candidates($journey, $journeyCard, $boundary, $asks['requests'], $asks['offers'], $demands, $changes),
        ];
    }

    /**
     * @return array{unread: int, places: Collection<int, UserPlace>}
     */
    private function scalars(string $userId): array
    {
        $row = DB::connection(ReadConnection::NAME)->selectOne(
            'select (select count(*) from notifications where user_id = ? and channel = ? and read_at is null and dismissed_at is null) as unread, '
            .'(select json_arrayagg(json_object(\'id\', id, \'user_id\', user_id, \'kind\', kind, \'name\', name, \'label\', label, \'area_label\', area_label, \'place_id\', place_id, \'lat\', lat, \'lng\', lng)) from user_places where user_id = ?) as places',
            [$userId, NotificationChannel::InApp->value, $userId],
        );

        $places = json_decode((string) ($row->places ?? '[]'), true) ?: [];

        return [
            'unread' => (int) ($row->unread ?? 0),
            'places' => UserPlace::hydrate(is_array($places) ? $places : []),
        ];
    }

    /**
     * @return Collection<int, CommuteDemand>
     */
    private function watching(string $userId): Collection
    {
        return CommuteDemand::query()
            ->where('passenger_user_id', $userId)
            ->where('status', CommuteDemandStatus::Active->value)
            ->select('commute_demands.*')
            ->selectRaw('count(*) over () as watching_total')
            ->selectSub(DB::table('match_notifications')
                ->join('commute_offers', 'commute_offers.id', '=', 'match_notifications.commute_offer_id')
                ->whereColumn('match_notifications.commute_demand_id', 'commute_demands.id')
                ->where('commute_offers.status', CommuteOfferStatus::Active->value)
                ->where('commute_offers.intake', CommuteIntake::Open->value)
                ->where('commute_offers.operation', CommuteOperation::Running->value)
                ->selectRaw('count(*)'), 'match_count')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::WATCHING)
            ->get();
    }

    /**
     * @return Collection<int, Booking>
     */
    private function journeyCandidates(User $user): Collection
    {
        $userId = (string) $user->id;
        $base = fn (): Builder => Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->where('bookings.passenger_user_id', $userId)
            ->select('bookings.*')
            ->withExists(['ratings as rated_by_viewer' => fn ($query) => $query->where('reviewer_user_id', $userId)]);

        $upcoming = $base()
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->where(fn (Builder $query) => $query
                ->where('scheduled_trips.departure_at', '>=', now())
                ->orWhereIn('scheduled_trips.status', self::LIVE))
            ->whereNotIn('scheduled_trips.status', [ScheduledTripStatus::Completed, ScheduledTripStatus::Cancelled])
            ->orderBy('scheduled_trips.departure_at')
            ->orderBy('bookings.id')
            ->limit(1);

        $late = $base()
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->where('scheduled_trips.status', ScheduledTripStatus::Scheduled->value)
            ->where('scheduled_trips.departure_at', '<=', now())
            ->where('scheduled_trips.departure_at', '>=', now()->subDay())
            ->orderBy('scheduled_trips.departure_at')
            ->limit(5);

        $outcomes = $base()
            ->whereIn('bookings.status', BookingStatus::OUTCOMES_TO_SEE)
            ->whereNull('bookings.outcome_seen_at')
            ->where('scheduled_trips.departure_at', '>=', now()->subDays(self::UNSEEN_OUTCOME_DAYS))
            ->orderByDesc('scheduled_trips.departure_at')
            ->limit(20);

        $unrated = $base()
            ->where('bookings.status', BookingStatus::Completed->value)
            ->whereDoesntHave('ratings', fn ($query) => $query->where('reviewer_user_id', $userId))
            ->where('scheduled_trips.departure_at', '>=', now()->subDays(self::RATING_DAYS))
            ->orderByDesc('scheduled_trips.departure_at')
            ->limit(5);

        $cancelled = $base()
            ->where('bookings.status', BookingStatus::CancelledByDriver->value)
            ->whereNotNull('scheduled_trips.cancelled_reason')
            ->where('scheduled_trips.departure_at', '>=', now()->subDay())
            ->orderByDesc('bookings.cancelled_at')
            ->limit(5);

        $rows = $upcoming->unionAll($late)->unionAll($outcomes)->unionAll($unrated)->unionAll($cancelled)->get()->unique('id')->values();

        return $this->hydrate($rows, $user);
    }

    /**
     * @param  Collection<int, Booking>  $rows
     * @return Collection<int, Booking>
     */
    private function hydrate(Collection $rows, User $user): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $rows->load([
            'scheduledTrip' => fn ($query) => $query->withCount([
                'bookings as attendance_coming' => fn ($inner) => $inner->where('status', BookingStatus::Confirmed->value)->where('attendance_answer', AttendanceAnswer::Coming->value),
                'bookings as attendance_away' => fn ($inner) => $inner->where('attendance_answer', AttendanceAnswer::Away->value),
                'bookings as attendance_confirmed' => fn ($inner) => $inner->where('status', BookingStatus::Confirmed->value),
            ]),
            'scheduledTrip.tripSession',
            'scheduledTrip.navigationStops',
            'attendance',
        ]);

        $offers = CommuteSnapshot::many($rows->map(fn (Booking $booking): string => (string) $booking->scheduledTrip->commute_offer_id));

        foreach ($rows as $booking) {
            $trip = $booking->scheduledTrip;
            $offer = $offers->get((string) $trip->commute_offer_id);
            $trip->setRelation('commuteOffer', $offer);
            $trip->setRelation('commuteSchedule', $offer?->schedule);
            $booking->setRelation('passenger', $user);
        }

        return $rows;
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     */
    private function choose(Collection $bookings, string $userId): ?Booking
    {
        $byDeparture = $bookings->sortBy(fn (Booking $booking): string => $booking->scheduledTrip->departure_at->format('Y-m-d H:i:s').'|'.$booking->id)->values();

        $now = $byDeparture->first(fn (Booking $booking): bool => $booking->status === BookingStatus::Confirmed
            && (in_array($booking->scheduledTrip->status, self::LIVE, true)
                || ($booking->scheduledTrip->status === ScheduledTripStatus::Scheduled
                    && $booking->scheduledTrip->departure_at->lte(now())
                    && $this->isTodayFor($booking->scheduledTrip))));

        if ($now !== null) {
            return $now;
        }

        $outcome = $this->unseenOutcome($bookings, $userId);

        if ($outcome !== null) {
            return $outcome;
        }

        $upcoming = $byDeparture->first(fn (Booking $booking): bool => $booking->status === BookingStatus::Confirmed
            && ! in_array($booking->scheduledTrip->status, [ScheduledTripStatus::Completed, ScheduledTripStatus::Cancelled], true)
            && ($booking->scheduledTrip->departure_at->gte(now()) || in_array($booking->scheduledTrip->status, self::LIVE, true)));

        if ($upcoming !== null) {
            return $upcoming;
        }

        return $byDeparture->reverse()->first(fn (Booking $booking): bool => $booking->status === BookingStatus::Completed
            && ! (bool) $booking->getAttribute('rated_by_viewer')
            && ! $this->ratings->deadlineFor($booking)->isPast());
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     */
    private function unseenOutcome(Collection $bookings, string $userId): ?Booking
    {
        $candidates = $bookings
            ->filter(fn (Booking $booking): bool => in_array($booking->status, BookingStatus::OUTCOMES_TO_SEE, true)
                && $booking->outcome_seen_at === null
                && $booking->scheduledTrip->departure_at->gte(now()->subDays(self::UNSEEN_OUTCOME_DAYS)))
            ->filter(fn (Booking $candidate): bool => $candidate->status !== BookingStatus::Completed
                || HomeJourney::for($candidate, $this->ratings, $userId)->canRate())
            ->map(fn (Booking $candidate): array => ['booking' => $candidate, 'endedAt' => $this->endedAt($candidate, $userId)])
            ->sortByDesc(fn (array $row): string => $row['endedAt']->format('Y-m-d H:i:s.u').'|'.$row['booking']->getKey())
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        $outcome = $candidates->first()['booking'];
        $batchIds = $outcome->status === BookingStatus::CancelledByDriver
            ? CancellationBatch::of($outcome)->pluck('bookings.id')->all()
            : [(string) $outcome->id];

        $older = $candidates->pluck('booking.id')->reject(fn (string $id): bool => in_array($id, $batchIds, true))->values()->all();
        $stale = $candidates->first()['endedAt']->lt(now()->subHours(max(1, (int) config('rafeeq.home.ended_journey_fresh_hours'))));
        $seen = $stale ? array_values(array_unique([...$older, ...$batchIds])) : $older;

        if ($seen !== []) {
            Booking::on(ReadConnection::primary())->whereIn('id', $seen)->whereNull('outcome_seen_at')->update(['outcome_seen_at' => now()]);
        }

        if ($stale) {
            return null;
        }

        if ($outcome->status !== BookingStatus::CancelledByDriver) {
            return $outcome;
        }

        $first = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->select('bookings.*')
            ->whereIn('bookings.id', $batchIds)
            ->whereNull('bookings.outcome_seen_at')
            ->orderBy('scheduled_trips.departure_at')
            ->orderBy('bookings.id')
            ->first();

        if ($first === null) {
            return $outcome;
        }

        return $bookings->first(fn (Booking $booking): bool => $booking->id === $first->id)
            ?? $this->hydrate($first->newCollection([$first]), $bookings->first()->passenger)->first();
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, mixed>|null
     */
    private function canceledTrip(Collection $bookings, string $userId): ?array
    {
        $booking = $bookings
            ->filter(fn (Booking $candidate): bool => $candidate->status === BookingStatus::CancelledByDriver
                && $candidate->scheduledTrip->cancelled_reason !== null
                && $candidate->scheduledTrip->departure_at->gte(now()->subDay()))
            ->sortByDesc(fn (Booking $candidate): string => ($candidate->cancelled_at?->format('Y-m-d H:i:s.u') ?? '').'|'.$candidate->id)
            ->first(fn (Booking $candidate): bool => $candidate->scheduledTrip->tripSession !== null
                && $this->isTodayFor($candidate->scheduledTrip)
                && ! $this->bookedAlternativeSince($userId, $candidate));

        if ($booking === null) {
            return null;
        }

        $trip = $booking->scheduledTrip;

        try {
            $from = $this->alternatives->requestPoints($booking)['pickup'] ?? null;
        } catch (Throwable) {
            $from = null;
        }

        return [
            'bookingId' => (string) $booking->getKey(),
            'tripId' => (string) $trip->getKey(),
            'commuteId' => (string) $trip->commute_offer_id,
            ...JourneyCard::route($trip->commuteOffer),
            'driverName' => $trip->commuteOffer->driverProfile->user->public_first_name,
            'date' => $trip->trip_date->toDateString(),
            'departureAt' => $trip->departure_at->toIso8601String(),
            'departureLocal' => $trip->departure_local->format('Y-m-d H:i:s'),
            ...TripTimes::fields($trip),
            'cancelledAt' => $booking->cancelled_at?->toIso8601String(),
            'searchedFrom' => $from,
        ];
    }

    private function bookedAlternativeSince(string $userId, Booking $cancelled): bool
    {
        $since = $cancelled->cancelled_at ?? $cancelled->updated_at;

        return Booking::query()
            ->where('passenger_user_id', $userId)
            ->whereIn('status', [BookingStatus::Confirmed, BookingStatus::Pending])
            ->where('created_at', '>=', $since)
            ->whereKeyNot($cancelled->getKey())
            ->exists()
            || SeatRequest::query()
                ->where('passenger_user_id', $userId)
                ->where('status', SeatRequestStatus::Pending)
                ->where('created_at', '>=', $since)
                ->exists();
    }

    private function endedAt(Booking $booking, string $userId): CarbonInterface
    {
        $at = $booking->status === BookingStatus::Completed
            ? HomeJourney::for($booking, $this->ratings, $userId)->completedAt() ?? $booking->scheduledTrip->departure_at
            : $booking->cancelled_at ?? $booking->updated_at;

        return $at ?? $booking->scheduledTrip->departure_at;
    }

    private function isTodayFor(ScheduledTrip $trip): bool
    {
        $timezone = $trip->commuteSchedule?->timezone ?? config('app.timezone');

        return $trip->departure_local->isSameDay(Carbon::now($timezone));
    }

    /**
     * @return array{0: array<string, mixed>, 1: Card}
     */
    private function journeyCard(Request $request, Booking $booking): array
    {
        $trip = $booking->scheduledTrip;
        $offer = $trip->commuteOffer;
        $driver = $offer->driverProfile;
        $userId = (string) $request->user()->id;

        $state = HomeJourney::for($booking, $this->ratings, $userId);
        $phase = $state->phase();
        $resource = (new BookingResource($booking))->resolve($request);
        $route = JourneyCard::route($offer);
        $card = PassengerBookingCard::for($booking);

        return [[
            ...$resource,
            'card' => $card->toArray(),
            'phase' => $phase,
            'tripSessionId' => $trip->tripSession === null ? null : (string) $trip->tripSession->id,
            ...$route,
            ...TripTimes::fields($trip),
            ...JourneyCard::timing($trip),
            'driverStartLocal' => $state->driverStartLocal(),
            'attendance' => JourneyCard::attendance($trip),
            'daysMask' => $state->daysMask(),
            'pausedFrom' => $offer->paused_from?->toDateString(),
            'pickup' => $state->pickup($resource['meetingPoint'], $route['originLabel']),
            'dropoff' => $state->dropoff(
                $resource['dropoffPoint'],
                $route['destinationLabel'],
                is_string($resource['dropoffEtaAt'] ?? null) ? $resource['dropoffEtaAt'] : null,
                is_string($resource['dropoffEtaLocal'] ?? null) ? $resource['dropoffEtaLocal'] : null,
            ),
            'live' => $state->live(),
            'checkIn' => $state->checkIn(),
            'canLeaveWithoutFee' => $state->canLeaveWithoutFee(),
            'endedAt' => $state->endedAt(),
            ...in_array($phase, HomeJourney::ENDED, true) ? $this->alternatives($booking) : ['alternatives' => [], 'alternativesCount' => null],
            'completedAt' => $state->completedAt()?->toIso8601String(),
            'canRate' => $state->canRate(),
            'isSeen' => $booking->outcome_seen_at !== null,
            'sameCancellation' => CancellationBatch::summary($booking),
            'isOneRide' => $booking->seatRequest?->commitment === SeatRequestCommitment::OneRide,
            'driver' => [
                ...PersonSummary::for($driver->user, $request->user(), asDriver: true),
                'completedTrips' => $driver->completed_trips_count,
            ],
            'vehicle' => JourneyCard::vehicle($offer, $booking->status, $trip, (string) $booking->getKey()),
        ], $card];
    }

    /**
     * @return array{alternatives: list<array<string, mixed>>, alternativesCount: int}
     */
    private function alternatives(Booking $booking): array
    {
        return Cache::remember(
            "home:alternatives:v2:{$booking->getKey()}",
            self::ALTERNATIVES_TTL_SECONDS,
            function () use ($booking): array {
                try {
                    $results = $this->alternatives->execute($booking)['results'];
                } catch (DomainException) {
                    return ['alternatives' => [], 'alternativesCount' => 0];
                }

                $cards = [];

                foreach (array_slice($results, 0, self::ALTERNATIVES) as $result) {
                    $offer = $result->offer;

                    $cards[] = [
                        'commuteId' => $offer->id,
                        'tripId' => $result->trip->id,
                        'departureAt' => $result->trip->departure_at->toIso8601String(),
                        'departureLocal' => $result->trip->departure_local->format('Y-m-d H:i:s'),
                        ...TripTimes::fields($result->trip),
                        ...JourneyCard::route($offer),
                        'seatsAvailable' => (int) max(0, $result->trip->seats_total - $result->trip->seats_taken),
                        'driver' => ['publicFirstName' => $offer->driverProfile->user->public_first_name],
                    ];
                }

                return ['alternatives' => $cards, 'alternativesCount' => count($results)];
            },
        );
    }
}
