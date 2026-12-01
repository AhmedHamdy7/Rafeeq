<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\SeatRequestKind;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\OtherConfirmedCommutes;
use App\Domains\Booking\Support\PickupEta;
use App\Domains\Booking\Support\RequestFit;
use App\Domains\Booking\Support\ReturnOptions;
use App\Domains\Booking\Support\RideAlternatives;
use App\Domains\Booking\Support\StandbyAvailability;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Support\SeatRequestCardState;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteState;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\NearPlace;
use App\Domains\Geo\Support\WalkEstimate;
use App\Domains\Matching\Support\PassengerStanding;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Shared\ValueObjects\Distance;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Support\Avatar;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A seat request, shown to whichever side is looking at it.
 *
 * The passenger appears as a public first name and a trust level — the same
 * restraint as everywhere else. A driver deciding who rides in their car needs to
 * recognise a person and see what has been verified about them; they do not need
 * a full name or a phone number, and they never see gender.
 *
 * @mixin SeatRequest
 */
final class SeatRequestResource extends JsonResource
{
    /**
     * Set by the driver's inbox, which works it out once for the page — see
     * {@see OtherConfirmedCommutes}. Null everywhere else, and then the field is absent.
     */
    private ?bool $hasOtherConfirmedCommute = null;

    private bool $driverView = false;

    private bool $withAlternatives = false;

    private bool $withReturnOptions = false;

    public function forDetail(): self
    {
        $this->withReturnOptions = true;
        $this->withAlternatives = in_array($this->resource->status, [SeatRequestStatus::Rejected, SeatRequestStatus::Expired], true);

        return $this;
    }

    private ?array $routeImpact = null;

    /**
     * The passenger's state, for the driver deciding on her request (Feature 03 R-2).
     */
    public function withPassengerState(bool $hasOtherConfirmedCommute): self
    {
        $this->hasOtherConfirmedCommute = $hasOtherConfirmedCommute;

        return $this;
    }

    /**
     * What the passenger's own view of a request reads (DISCOVER-13), eager-loaded by her list and
     * loaded here for a single one. The upcoming days only: the times are worked out on the next
     * day the request covers.
     *
     * @return array<int|string, mixed>
     */
    public function asDriverRow(?array $routeImpact): self
    {
        $this->driverView = true;
        $this->routeImpact = $routeImpact;

        return $this;
    }

    public static function driverRelations(): array
    {
        return [
            'groupLegs.commuteOffer',
            'groupLegs.scheduledTrip',
            'waitlistEntries',
            'passenger.stats',
            'passenger.verifications',
            'scheduledTrip.commuteOffer.locations',
            'commuteOffer.locations',
            'commuteOffer.scheduledTrips' => fn ($query) => $query
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now())
                ->orderBy('departure_at')
                ->limit(60),
        ];
    }

    public static function passengerRelations(): array
    {
        return [
            'groupLegs.commuteOffer',
            'groupLegs.scheduledTrip',
            'waitlistEntries',
            'nextBooking',
            'scheduledTrip',
            'commuteOffer.locations',
            'commuteOffer.vehicle',
            'commuteOffer.group',
            'commuteOffer.driverProfile.user.stats',
            'commuteOffer.driverProfile.user.verifications',
            'commuteOffer.scheduledTrips' => fn ($query) => $query
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now())
                ->orderBy('departure_at')
                ->limit(60),
        ];
    }

    public function toArray(Request $request): array
    {
        /*
         * 🔴 The commute summary and the times are for the PASSENGER's own screens — the pending
         * request (F3P-51) and the counteroffer (B09). The driver reviewing it already knows his
         * own commute; he is sent none of this.
         */
        $hers = $request->user()?->id === $this->passenger_user_id;

        if ($hers) {
            $this->resource->loadMissing(self::passengerRelations());
        }

        $day = $hers ? $this->dayInView() : null;

        return [
            'id' => $this->id,
            'commuteId' => $this->commute_offer_id,
            'tripId' => $this->scheduled_trip_id,
            'status' => strtoupper($this->status->value),
            'bookingId' => $hers && $this->status === SeatRequestStatus::Approved ? $this->nextBooking?->id : null,
            'commitment' => $this->commitment->value,

            /*
             * 🔴 What she is asking for (Feature 03 R-1/R-2, BOOK-18, BOOK-34): `seat_request`, or
             * `waitlist_application` — the day is full, or she already rides with somebody else
             * at that time. On an application the driver's yes is
             * `POST /driver/seat-requests/{id}/waitlist`: it puts her on his list. It can change
             * from `seat_request` to `waitlist_application` while it waits (another driver
             * confirmed her, or the day filled up), never back.
             */
            'kind' => ($this->kind ?? SeatRequestKind::SeatRequest)->value,

            'tripDate' => $this->when($this->driverView, fn (): ?string => $this->dayInView()?->trip_date->toDateString()),
            'departureLocal' => $this->when($this->driverView, fn (): ?string => $this->dayInView()?->departure_local?->format('Y-m-d H:i:s')),
            'originLabel' => $this->when($this->driverView, fn (): ?string => JourneyCard::route($this->commuteOffer)['originLabel']),
            'destinationLabel' => $this->when($this->driverView, fn (): ?string => JourneyCard::route($this->commuteOffer)['destinationLabel']),
            'impact' => $this->when($this->driverView, fn (): ?array => $this->routeImpact),
            'fit' => $this->when($this->driverView, fn (): array => $this->fit()),
            'rider' => $this->when($this->driverView && $this->resource->relationLoaded('passenger'), fn (): array => $this->rider($request)),
            'days' => $this->when($this->driverView, fn (): array => $this->days()),
            'suggestedStop' => $this->when($this->driverView, fn (): ?array => $this->suggestedStop()),
            $this->mergeWhen($this->driverView, fn (): array => CommuteState::fields($this->commuteOffer)),

            /*
             * Whether she already holds a confirmed future seat on ANOTHER commute (BOOK-34).
             * Only in the driver's inbox (`GET /driver/seat-requests`); a bare boolean, never
             * which commute or which driver.
             */
            'hasOtherConfirmedCommute' => $this->when(
                $this->hasOtherConfirmedCommute !== null,
                fn (): bool => (bool) $this->hasOtherConfirmedCommute,
            ),

            /*
             * 🔴 She asked to join a run that was already moving (Feature 03 v5 §416). Published so
             * the driver's app can put it in the **separate sheet** v5 describes rather than mixed
             * into tomorrow's requests — the two need completely different attention: one is a
             * decision for this minute, with `expiresAt` three minutes out, and the other can wait
             * until she parks.
             */
            'requestedDuringRide' => (bool) $this->requested_during_ride,
            'requestedDaysMask' => $this->requested_days_mask,
            'dates' => $this->askedDates(),
            'seats' => $this->seats,
            'meetingPreference' => $this->meeting_preference->value,

            /*
             * 🔴 The two points she chose (Feature 03 v5 §2). Always present: both are required to
             * create a request, so a client never has to handle a missing one.
             *
             * 🔒 Exact, and unlike {@see BookingResource} that is right here. This payload is
             * reached from her own request list and from the driver's review of a request on her
             * own commute — v5 §4: "the driver can see a passenger's pending proposed points only
             * inside their own request review". The driver is being asked to decide whether that
             * detour is acceptable, and she cannot judge a rounded pin.
             */
            'pickup' => [
                ...$this->chosenPoint('pickup'),
                /*
                 * When the car should reach it on the day in view (DISCOVER-13, -14) — her own
                 * view only, null for the driver's. An estimate along the published route.
                 */
                'estimatedAt' => $this->etaAt($day, 'pickup')?->toIso8601String(),
                'estimatedLocal' => $day === null ? null : PickupEta::local($day, $this->etaAt($day, 'pickup')),
            ],
            'dropoff' => [
                ...$this->chosenPoint('dropoff'),
                'estimatedArrivalAt' => $this->etaAt($day, 'dropoff')?->toIso8601String(),
                'estimatedArrivalLocal' => $day === null ? null : PickupEta::local($day, $this->etaAt($day, 'dropoff')),
                // The arrival the driver PROMISED at the end of his route that day.
                'promisedArrivalLocal' => $day === null ? null : PassengerStanding::promisedArrivalLocal($day),
            ],

            // B1: the commute's direction, for the Going / Return tag.
            'direction' => $this->relationLoaded('commuteOffer') ? $this->commuteOffer?->direction->value : null,

            // B9, driver only: `booked` / `pending` when she also holds a seat or an open request on
            // the linked Going / Return commute on the same days; null otherwise.
            'alsoOnLinked' => $this->when(! $hers, fn (): ?string => LinkedRiders::forSeatRequest($this->resource)),

            /*
             * The place the driver proposed instead, while it is waiting on the passenger (v5 §2).
             *
             * Absent entirely unless there is one, rather than present with nulls: a client should
             * render the counteroffer screen on the presence of this key, and a hash of nulls would
             * have it render an empty proposal for every ordinary request.
             *
             * 🔴 Only the end she actually moved appears. A counteroffer that touches the drop-off
             * leaves `pickup` null here, so the passenger is shown one decision rather than being
             * asked to re-agree to her own choice.
             */
            'counteroffer' => $this->when($this->counteroffered_at !== null, fn (): array => [
                'pickup' => $this->proposedPoint('pickup'),
                'dropoff' => $this->proposedPoint('dropoff'),
                'note' => $this->counteroffer_note,
                'allowKeep' => (bool) $this->counteroffer_allow_keep,
                'askedPoint' => $this->offerPoint('requested', $day ?? $this->loadedDay()),
                'suggestedPoint' => $this->counteroffer_pickup_lat === null ? null : $this->offerPoint('counteroffer', $day ?? $this->loadedDay()),
                'sameArrival' => $this->suggestsADriverStop(),
                'answerBy' => $this->expires_at?->toIso8601String(),
                'at' => $this->counteroffered_at?->toIso8601String(),
                'answeredAt' => $this->counteroffer_answered_at?->toIso8601String(),
            ]),
            'requestGroupId' => $this->request_group_id,
            'returnLeg' => $this->returnLeg(),
            'declineReason' => $this->decline_reason_code === null ? null : ['code' => $this->decline_reason_code, 'note' => $this->decline_note],
            'returnOptions' => $this->when($this->withReturnOptions && $hers, fn (): ?array => ReturnOptions::for(
                (string) $this->passenger_user_id,
                $this->commuteOffer,
                $day?->trip_date,
                (float) $this->requested_pickup_lat,
                (float) $this->requested_pickup_lng,
                (float) $this->requested_dropoff_lat,
                (float) $this->requested_dropoff_lng,
                (string) $this->id,
            )),
            'alternatives' => $this->withAlternatives ? RideAlternatives::forRequest($this->resource) : null,
            'seenAt' => $this->seen_at?->toIso8601String(),
            'origin' => $this->origin_lat === null ? null : ['lat' => (float) $this->origin_lat, 'lng' => (float) $this->origin_lng, 'label' => $this->origin_label],
            'card' => ($hers ? SeatRequestCardState::forPassenger($this->status, $this->updated_at) : SeatRequestCardState::forDriver($this->status, $this->updated_at))->toArray(),

            'introMessage' => $this->intro_message,
            'paymentType' => $this->payment_type->value,
            // A moment, not a flag: in a dispute what matters is when they agreed.
            'agreedToRulesAt' => $this->agreed_to_rules_at->toIso8601String(),
            'waitingWeekdays' => $this->waitingWeekdays(),

            /*
             * Whether she can ride today, on a waiting-list membership (Feature 03 v5 §8).
             *
             * 🔴 Computed against the commute's own local day rather than published as the stored
             * date, because the stored date goes stale and the switch does not: a woman who said
             * "not today" yesterday is available now, and a client rendering a raw date would have
             * to work out which timezone's midnight ended it. `true` is the normal answer, including
             * for anybody not on a waiting list at all.
             */
            'availableToday' => StandbyAvailability::isAvailableToday($this->resource),
            'responseNote' => $this->response_note,
            'respondedAt' => $this->responded_at?->toIso8601String(),
            'endedAt' => in_array($this->status, [SeatRequestStatus::Pending, SeatRequestStatus::Approved, SeatRequestStatus::Waitlisted, SeatRequestStatus::Counteroffered], true)
                ? null
                : ($this->ended_at ?? $this->responded_at ?? $this->updated_at)?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            // TRIPS-12: when the driver put her on the waiting list — the moment she joined it — or
            // null when she is not on one.
            // TRIPS-22: while she has paused her seat — `pausedUntil` is the last day of the pause
            // (YYYY-MM-DD), or null with `pausedAt` set for "no end date".
            'pausedAt' => $this->paused_at?->toIso8601String(),
            'pausedUntil' => $this->paused_until?->toDateString(),
            'joinedWaitlistAt' => $this->resource->joinedWaitlistAt()?->toIso8601String(),
            // Only a request to join a run that is already moving has a deadline (three
            // minutes). Every other request is null here: it stays open until answered.
            'answerBy' => $this->expires_at?->toIso8601String(),
            'answerByLocal' => $this->expires_at?->setTimezone('Africa/Cairo')->format('Y-m-d H:i:s'),
            'createdAt' => $this->created_at->toIso8601String(),

            /*
             * The driver deciding who rides in their car reads this. Screen 28 shows a
             * rating, a trip count, an on-time rate and named verification badges — a
             * bare first name is not enough to make that decision on, and a full name
             * is more than it takes.
             */
            'passenger' => $this->when(
                $this->resource->relationLoaded('passenger'),
                fn () => PersonSummary::for($this->passenger, $request->user()),
            ),

            /*
             * The commute she asked to ride, as her request screens draw it (DISCOVER-13): its two
             * ends, the day in view, the price, the driver and the car. The same restraint as a
             * search result — a public first name, no plate, no route line. Only in her own view.
             */
            'commute' => $this->when($hers, fn (): array => $this->commuteSummary($request, $day)),
        ];
    }

    /**
     * The day her request is about right now: the one she asked for, or — for a recurring request
     * — the commute's next upcoming day on the weekdays she asked for.
     */
    /**
     * @return array{level: string, pickupIsYourStop: bool, stopLabel: ?string, addedMinutes: ?int, arrivesOnTime: ?bool, projectedArrivalLocal: ?string, lateMinutes: ?int, leg: string, dropoffLabel: ?string, stillLeaveAtLocal: ?string}
     */
    private function fit(): array
    {
        $offer = $this->commuteOffer;
        $pickup = new Coordinate((float) $this->requested_pickup_lat, (float) $this->requested_pickup_lng);
        $level = $this->fit_level ?? RequestFit::level($offer, $pickup, new Coordinate((float) $this->requested_dropoff_lat, (float) $this->requested_dropoff_lng));
        $day = $this->dayInView();

        return RequestFit::card(
            $level,
            RequestFit::stopNear($offer->locations, $pickup, [CommuteLocationType::Origin, CommuteLocationType::Pickup]),
            $this->requested_pickup_label,
            $this->requested_dropoff_label,
            $offer->direction,
            $this->routeImpact,
            $day?->departure_local?->format('H:i'),
        );
    }

    /**
     * @return array{stopId: string, label: ?string, walkMinutes: int, addedMinutes: int}|null
     */
    private function suggestedStop(): ?array
    {
        $stop = $this->suggested_stop;

        return is_array($stop) ? [
            'stopId' => (string) ($stop['stopId'] ?? ''),
            'label' => isset($stop['label']) ? (string) $stop['label'] : null,
            'walkMinutes' => (int) ($stop['walkMinutes'] ?? 0),
            'addedMinutes' => (int) ($stop['addedMinutes'] ?? 0),
        ] : null;
    }

    /**
     * @return array{firstName: ?string, rating: ?float, rides: int, onTimeRate: ?float, photoUrl: ?string}
     */
    private function rider(Request $request): array
    {
        $person = PersonSummary::for($this->passenger, $request->user());

        return [
            'firstName' => $person['publicFirstName'],
            'rating' => $person['rating'],
            'rides' => $person['completedTrips'],
            'onTimeRate' => $person['onTimeRate'],
            'photoUrl' => Avatar::urlFor($this->passenger),
            'verified' => in_array(VerificationType::GovernmentId->value, $person['verifiedLevels'], true),
        ];
    }

    /**
     * @return list<array{date: string, state: string}>
     */
    private function days(): array
    {
        $trips = $this->scheduled_trip_id !== null
            ? collect([$this->scheduledTrip])->filter()
            : collect($this->commuteOffer?->scheduledTrips ?? [])
                ->filter(fn (ScheduledTrip $trip): bool => $this->requested_days_mask === null || DaysMask::fromBits((int) $this->requested_days_mask)->includesDate($trip->trip_date))
                ->unique(fn (ScheduledTrip $trip): int => DaysMask::bitForDate($trip->trip_date));

        $days = [];

        foreach ($trips as $trip) {
            $free = (int) $trip->seats_total - (int) $trip->seats_taken;

            $days[] = [
                'date' => $trip->trip_date->toDateString(),
                'state' => $free < (int) $this->seats ? 'full' : ($free === (int) $this->seats ? 'last_seat' : 'seat'),
            ];
        }

        return $days;
    }

    public function dayInView(): ?ScheduledTrip
    {
        if ($this->scheduled_trip_id !== null && $this->scheduledTrip !== null) {
            return $this->scheduledTrip;
        }

        $mask = $this->requested_days_mask;

        foreach ($this->commuteOffer?->scheduledTrips ?? [] as $trip) {
            if ($mask === null || DaysMask::fromBits((int) $mask)->includesDate($trip->trip_date)) {
                return $trip;
            }
        }

        return null;
    }

    /**
     * @param  'pickup'|'dropoff'  $kind
     */
    private function etaAt(?ScheduledTrip $day, string $kind): ?CarbonImmutable
    {
        if ($day === null || $this->commuteOffer === null || $this->{"requested_{$kind}_lat"} === null) {
            return null;
        }

        return PickupEta::alongRoute(app(GeoQueryEngine::class), $this->commuteOffer, $day, new Coordinate(
            (float) $this->{"requested_{$kind}_lat"},
            (float) $this->{"requested_{$kind}_lng"},
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function commuteSummary(Request $request, ?ScheduledTrip $day): array
    {
        $offer = $this->commuteOffer;
        $price = $day?->seat_price_piastres ?? $offer->seat_price_piastres;

        return [
            ...JourneyCard::route($offer),
            'promisedDepartureAt' => $day?->promised_departure_at?->toIso8601String(),
            'promisedDepartureLocal' => $day === null ? null : TripTimes::local($day, $day->promised_departure_at),
            'estimatedArrivalAt' => $day === null ? null : TripTimes::estimatedArrival($day)?->format(DATE_ATOM),
            'estimatedArrivalLocal' => $day === null ? null : TripTimes::local($day, TripTimes::estimatedArrival($day)),
            'direction' => $offer->direction->value,
            // B3, S6: the published Return of this Going commute, for "Need a ride back too?".
            'returnCommute' => ReturnSuggestion::for($this->resource, $offer),
            // TRIPS-12: the commute's group, so the card can open the group once she is in it.
            'commuteGroupId' => $offer->group?->id,
            'tripId' => $day?->id,
            'tripDate' => $day?->trip_date->toDateString(),
            'departureAt' => $day?->departure_at->toIso8601String(),
            'departureLocal' => $day?->departure_local->format('Y-m-d H:i:s'),
            'seatPricePiastres' => $price === null ? null : (int) $price,
            // ⚠️ Deprecated alias (DISCOVER-15). Same value.
            'pricePerSeatPiastres' => $price === null ? null : (int) $price,
            'driver' => [
                ...PersonSummary::for($offer->driverProfile->user, $request->user(), asDriver: true),
                'completedTrips' => $offer->driverProfile->completed_trips_count,
            ],
            'vehicle' => [
                'make' => $offer->vehicle?->make,
                'model' => $offer->vehicle?->model,
                'colour' => LocalisedLabel::of($offer->vehicle?->colour),
                'tier' => $offer->vehicle?->tierOrDefault()->value,
                'hasAc' => (bool) $offer->vehicle?->has_ac,
            ],
        ];
    }

    /**
     * One of the two points she chose, with where it came from.
     *
     * `source` travels with the coordinates because the two are different news to a driver. A point
     * she advertised herself is one she has already agreed to stop at; a pin the passenger dropped
     * is a proposal she has not seen before, and it is the one she is weighing. A screen that could
     * not tell them apart would present both as settled.
     *
     * @param  'pickup'|'dropoff'  $kind
     * @return array<string, mixed>
     */
    private function chosenPoint(string $kind): array
    {
        return [
            'lat' => (float) $this->{"requested_{$kind}_lat"},
            'lng' => (float) $this->{"requested_{$kind}_lng"},
            'label' => $this->{"requested_{$kind}_label"},
            'nearPlaceId' => NearPlace::id($this->{"requested_{$kind}_lat"}, $this->{"requested_{$kind}_lng"}),
            'nearLabel' => NearPlace::label($this->{"requested_{$kind}_lat"}, $this->{"requested_{$kind}_lng"}),
            'nearDistanceMetres' => NearPlace::metres($this->{"requested_{$kind}_lat"}, $this->{"requested_{$kind}_lng"}),
            'source' => $this->{"requested_{$kind}_source"}?->value,
            // Which advertised stop she picked, when she picked one rather than dropping a pin.
            'suggestionId' => $this->{"requested_{$kind}_suggestion_id"},
        ];
    }

    /**
     * One end of a driver's counteroffer, or null for the end she left alone.
     *
     * @param  'pickup'|'dropoff'  $kind
     * @return array<string, mixed>|null
     */
    /**
     * @return array{seatRequestId: string, commuteId: string, status: string, pickupLabel: ?string, pickupLocal: ?string, dropoffLabel: ?string}|null
     */
    private function returnLeg(): ?array
    {
        if ($this->request_group_id === null || ! $this->resource->relationLoaded('groupLegs')) {
            return null;
        }

        $leg = $this->groupLegs->first(fn (SeatRequest $other): bool => $other->id !== $this->id);

        if ($leg === null) {
            return null;
        }

        $day = $leg->scheduledTrip;
        $at = $day === null || $leg->commuteOffer === null ? null : PickupEta::alongRoute(app(GeoQueryEngine::class), $leg->commuteOffer, $day, new Coordinate((float) $leg->requested_pickup_lat, (float) $leg->requested_pickup_lng));

        return [
            'seatRequestId' => (string) $leg->id,
            'commuteId' => (string) $leg->commute_offer_id,
            'status' => strtoupper($leg->status->value),
            'pickupLabel' => $leg->requested_pickup_label,
            'pickupLocal' => $day === null || $at === null ? null : substr((string) PickupEta::local($day, $at), 11, 5),
            'dropoffLabel' => $leg->requested_dropoff_label,
        ];
    }

    /**
     * @return array{label: ?string, lat: float, lng: float, walkMinutes: ?int, pickupLocal: ?string}
     */
    private function offerPoint(string $prefix, ?ScheduledTrip $day): array
    {
        $point = new Coordinate((float) $this->{"{$prefix}_pickup_lat"}, (float) $this->{"{$prefix}_pickup_lng"});
        $offer = $this->resource->relationLoaded('commuteOffer') ? $this->commuteOffer : null;
        $at = $day === null || $offer === null ? null : PickupEta::alongRoute(app(GeoQueryEngine::class), $offer, $day, $point);

        return [
            'label' => $this->{"{$prefix}_pickup_label"},
            'lat' => $point->lat,
            'lng' => $point->lng,
            'walkMinutes' => $this->origin_lat === null ? null : WalkEstimate::between(new Coordinate((float) $this->origin_lat, (float) $this->origin_lng), $point)->minutes,
            'pickupLocal' => $day === null || $at === null ? null : substr((string) PickupEta::local($day, $at), 11, 5),
        ];
    }

    private function loadedDay(): ?ScheduledTrip
    {
        $offer = $this->resource->relationLoaded('commuteOffer') ? $this->commuteOffer : null;

        if ($offer === null || ! $offer->relationLoaded('scheduledTrips') || ($this->scheduled_trip_id !== null && ! $this->resource->relationLoaded('scheduledTrip'))) {
            return null;
        }

        return $this->dayInView();
    }

    private function suggestsADriverStop(): bool
    {
        if ($this->counteroffer_pickup_lat === null || ! $this->resource->relationLoaded('commuteOffer') || $this->commuteOffer === null || ! $this->commuteOffer->relationLoaded('locations')) {
            return false;
        }

        $point = new Coordinate((float) $this->counteroffer_pickup_lat, (float) $this->counteroffer_pickup_lng);

        return $this->commuteOffer->locations->contains(fn ($stop): bool => in_array($stop->type, [CommuteLocationType::Origin, CommuteLocationType::Pickup], true)
            && app(GeoQueryEngine::class)->distanceMeters($point, new Coordinate((float) $stop->lat, (float) $stop->lng))->isWithin(Distance::fromMetres(50)));
    }

    private function proposedPoint(string $kind): ?array
    {
        if ($this->{"counteroffer_{$kind}_lat"} === null) {
            return null;
        }

        return [
            'lat' => (float) $this->{"counteroffer_{$kind}_lat"},
            'lng' => (float) $this->{"counteroffer_{$kind}_lng"},
            'label' => $this->{"counteroffer_{$kind}_label"},
            'nearPlaceId' => NearPlace::id($this->{"counteroffer_{$kind}_lat"}, $this->{"counteroffer_{$kind}_lng"}),
            'nearLabel' => NearPlace::label($this->{"counteroffer_{$kind}_lat"}, $this->{"counteroffer_{$kind}_lng"}),
            'nearDistanceMetres' => NearPlace::metres($this->{"counteroffer_{$kind}_lat"}, $this->{"counteroffer_{$kind}_lng"}),
        ];
    }

    /**
     * @return list<string>
     */
    private function waitingWeekdays(): array
    {
        if (! in_array($this->status, WaitingList::LIVE_STATUSES, true)) {
            return [];
        }

        $days = [];

        foreach (WaitingList::weekdays($this->resource) as $day) {
            $days[] = $day->value;
        }

        return $days;
    }

    /**
     * @return list<string>|null
     */
    private function askedDates(): ?array
    {
        $dates = $this->resource->dates;

        if (! is_array($dates) || $dates === []) {
            return null;
        }

        $out = [];

        foreach ($dates as $date) {
            $out[] = (string) $date;
        }

        return $out;
    }
}
