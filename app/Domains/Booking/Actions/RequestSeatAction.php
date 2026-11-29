<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Booking\Enums\MeetingPreference;
use App\Domains\Booking\Enums\PaymentType;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestKind;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\AnswerDeadline;
use App\Domains\Booking\Support\AutoBook;
use App\Domains\Booking\Support\DuringRideRequests;
use App\Domains\Booking\Support\FirstRideDay;
use App\Domains\Booking\Support\RequestedPoints;
use App\Domains\Booking\Support\RequestEligibility;
use App\Domains\Booking\Support\RequestFit;
use App\Domains\Booking\Support\RequestKinds;
use App\Domains\Booking\Support\SeatAvailabilityChecker;
use App\Domains\Booking\Support\SeatGroupApproval;
use App\Domains\Booking\Support\SeatRequestOutcome;
use App\Domains\Booking\Support\SuggestedStop;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Identity\Enums\Gender;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Support\HardFilters;
use App\Domains\Matching\Support\SearchCriteria;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Support\PassengerDebt;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Support\PickupReachability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A passenger asking for a seat.
 *
 * Rafeeq does not book directly: the driver decides who rides with them. A request
 * is therefore a question, and the seat is not held while it is unanswered —
 * holding it would let one unanswered request block a seat somebody else would
 * have taken.
 *
 * Two things are enforced here that the product depends on.
 *
 * **Agreeing to the group's rules is mandatory.** `agreed_to_rules_at` is NOT
 * NULL in the schema and is checked here: a passenger who did not accept the
 * rules has not agreed to travel on the terms the group runs on, and a driver
 * approving them would be agreeing on their behalf.
 *
 * **Eligibility is re-checked with the same filters as the search.** Reusing
 * `HardFilters` rather than writing a second, simpler check is deliberate: a
 * passenger a driver blocked must not be able to request a seat by calling this
 * endpoint directly with an id obtained some other way. One implementation of
 * "may this person ride with this driver" means the two cannot drift apart.
 *
 * **A women-only commute is visible to everybody, and only a woman may ask**
 * (Feature 03 C-11, BOOK-31): anybody else gets `403 SEAT_REQUEST_WOMEN_ONLY`.
 */
final readonly class RequestSeatAction
{
    public function __construct(
        private SeatAvailabilityChecker $availability,
        private GeoQueryEngine $geo,
        private PickupReachability $reachability,
        private ApproveSeatRequestGroupAction $groupApprove,
        private RespondToSeatRequestAction $respond,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated upstream
     */
    public function execute(User $passenger, CommuteOffer $offer, array $input): SeatRequestOutcome
    {
        $going = $this->prepare($passenger, $offer, $input);
        $return = empty($input['withReturn']) ? null : $this->prepareReturn($passenger, $offer, $going);
        $instant = $this->booksAtOnce($passenger, $offer, $going, $return);

        return DB::transaction(function () use ($passenger, $offer, $going, $return, $instant): SeatRequestOutcome {
            $groupId = $return === null ? null : (string) Str::ulid();
            $request = $this->persist($passenger, $going, $groupId);
            $legs = [$request];

            if ($return !== null) {
                $legs[] = $this->persist($passenger, $return, $groupId, $request->expires_at === null ? null : CarbonImmutable::instance($request->expires_at));
            }

            $approval = null;

            if ($instant && $going['kind'] === SeatRequestKind::WaitlistApplication) {
                foreach ($legs as $leg) {
                    $this->respond->waitlist(SeatRequest::query()->findOrFail($leg->id), $offer->driverProfile->user);
                }
            } elseif ($instant) {
                $approval = $this->bookAtOnce($request, $offer);
            }

            $type = match (true) {
                $approval !== null => NotificationType::RiderAutoBooked,
                $going['kind'] === SeatRequestKind::WaitlistApplication => NotificationType::WaitlistApplicationReceived,
                default => NotificationType::SeatRequested,
            };

            Notifier::send($offer->driverProfile->user, $type,
                ['name' => $passenger->public_first_name],
                [
                    'seatRequestId' => $request->id,
                    'kind' => $going['kind']->value,
                    'fits' => $going['fit'] === FitLevel::Fits ? '1' : '0',
                    ...($groupId === null ? [] : ['requestGroupId' => $groupId]),
                ],
                dedupeKey: $type->value.':'.($groupId ?? $request->id),
            );

            if ($approval === null) {
                Notifier::send($passenger, NotificationType::SeatRequestSent,
                    ['name' => $offer->driverProfile->user->public_first_name],
                    [
                        'seatRequestId' => $request->id,
                        'commuteId' => $offer->id,
                        ...($groupId === null ? [] : ['requestGroupId' => $groupId]),
                    ],
                    dedupeKey: 'seat_request_sent:'.($groupId ?? $request->id),
                );
            }

            $changes = new CardChanges;

            foreach ($legs as $leg) {
                $changes->add((string) $passenger->id, CardKind::SeatRequest, (string) $leg->id)
                    ->add((string) $offer->driver_profile_id, CardKind::SeatRequest, (string) $leg->id);
            }

            $changes->flush();

            return new SeatRequestOutcome($request->refresh(), $approval);
        });
    }

    /**
     * @param  array<string, mixed>  $going
     * @param  array<string, mixed>|null  $return
     */
    private function booksAtOnce(User $passenger, CommuteOffer $offer, array $going, ?array $return): bool
    {
        if (! $offer->auto_book_enabled || $going['duringRide']) {
            return false;
        }

        if ($going['fit'] !== FitLevel::Fits || ($return !== null && $return['fit'] !== FitLevel::Fits)) {
            return false;
        }

        return AutoBook::riderOf($passenger);
    }

    private function bookAtOnce(SeatRequest $request, CommuteOffer $offer): ?SeatGroupApproval
    {
        try {
            $approval = $this->groupApprove->approveLegs($request, $offer->driverProfile->user, driverDecides: false);
        } catch (DomainException $refused) {
            if ($refused->errorCode !== ErrorCode::SeatUnavailable) {
                throw $refused;
            }

            return null;
        }

        SeatRequest::query()->where(fn ($query) => $query
            ->whereKey($request->id)
            ->when($request->request_group_id !== null, fn ($group) => $group->orWhere('request_group_id', $request->request_group_id)))
            ->update(['booked_instantly' => true]);

        foreach ($approval->approvals as $leg) {
            $leg->request->booked_instantly = true;
        }

        return $approval;
    }

    /**
     * @param  array<string, mixed>  $going
     * @return array<string, mixed>
     */
    private function prepareReturn(User $passenger, CommuteOffer $offer, array $going): array
    {
        $linked = $offer->isReturn() ? null : $offer->returnCommute()->first();

        if ($linked === null || $linked->status !== CommuteOfferStatus::Active) {
            throw DomainException::of(ErrorCode::ReturnNotLinked);
        }

        $input = $going['input'];
        $points = $going['points'];

        $returnTripId = null;

        if ($going['trip'] !== null) {
            $returnTripId = ScheduledTrip::query()
                ->where('commute_offer_id', $linked->id)
                ->where('trip_date', $going['trip']->trip_date->toDateString())
                ->value('id') ?? throw DomainException::of(ErrorCode::ReturnNotLinked, fields: ['date' => [$going['trip']->trip_date->toDateString()]]);
        }

        return $this->prepare($passenger, $linked, [
            ...$input,
            'scheduledTripId' => $returnTripId,
            'pickup' => ['lat' => $points->dropoff->lat, 'lng' => $points->dropoff->lng, 'label' => $points->dropoffLabel],
            'dropoff' => ['lat' => $points->pickup->lat, 'lng' => $points->pickup->lng, 'label' => $points->pickupLabel],
            'origin' => ['lat' => $points->dropoff->lat, 'lng' => $points->dropoff->lng, 'label' => $points->dropoffLabel],
            'meetingPreference' => null,
            'customPickupPlaceId' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function prepare(User $passenger, CommuteOffer $offer, array $input): array
    {
        if ($offer->driver_profile_id === $passenger->id) {
            throw DomainException::of(ErrorCode::CannotBookOwnCommute);
        }

        if (empty($input['agreedToRules'])) {
            throw DomainException::of(ErrorCode::RulesNotAgreed);
        }

        // P-4: cash only in the beta.
        PaymentType::from($input['paymentType'])->assertAvailable();

        $commitment = SeatRequestCommitment::from($input['commitment']);
        $trip = $this->tripFor($offer, $input, $commitment);

        CommuteGuards::assertTakingRequests($offer);

        // PAY-46: suspended for debt, booking is blocked until she pays.
        PassengerDebt::assertMayBook($passenger);
        $this->assertPassengerMayRide($passenger, $offer);
        $this->assertNoOpenRequest($passenger, $offer);
        $this->assertDaysAreOffered($offer, $input);

        /*
         * 🔴 A run that is already moving is a different question, and v5 §148 allows it: *"driver
         * may accept new active-ride requests if feasible"*. So the ordinary bookability check —
         * which refuses anything past its departure — is replaced rather than relaxed, because the
         * two sets of conditions have almost nothing in common. See
         * {@see assertMayJoinARunInProgress()}.
         */
        $duringRide = $trip !== null && DuringRideRequests::applies($trip);

        if ($trip !== null) {
            // The cheap half first, so a doomed request never costs a routing call.
            $duringRide
                ? DuringRideRequests::assertStillTakingRequests($trip)
                : $this->availability->assertTripIsBookable($trip);

            $this->availability->assertNoDuplicateBooking($trip, $passenger->id);
        }

        /*
         * 🔴 Her two points, resolved and checked before anything is written (Feature 03 v5 §2).
         *
         * Outside the transaction on purpose: this is the one step that may call a routing
         * provider, and holding a transaction open across a network call to measure a detour would
         * put a third party's latency inside a database lock.
         */
        $points = RequestedPoints::fromInput($this->geo, $offer, $input);

        /*
         * 🔴 And the expensive half: can a car that is already on the road still reach her?
         *
         * After the points are resolved, because the answer is about her pickup — and v5 leaves
         * the model open, so {@see PickupReachability} sets out what it is
         * measured from: how far along the route the car has got, and whether the detour fits in
         * the slack left before the arrival the people aboard were promised.
         */
        if ($duringRide) {
            $this->reachability->assertReachable($trip, $points->pickup);
        }

        /*
         * 🔴 What she is asking for (Feature 03 R-1, BOOK-17, BOOK-18, BOOK-33): a seat, or — on a
         * day that is full, or at a time she already rides with somebody else — a place on the
         * waiting list. Never a refusal: "Request to join waiting list" is the whole of what the
         * app offers on a full commute, and it used to answer that with an error for a recurring
         * request. Decided on what the days look like now; see {@see RequestKinds::atRequest()}.
         */
        $expiresAt = $duringRide
            ? now()->addMinutes((int) config('rafeeq.booking.during_ride_request_expiry_minutes'))
            : $this->deadline($offer, $trip, $input, $points->pickup);

        $kind = $duringRide
            ? SeatRequestKind::SeatRequest
            : RequestKinds::atRequest($offer, $trip, $commitment, $input['requestedDaysMask'] ?? null, (int) ($input['seats'] ?? 1), $passenger->id);

        $offer->loadMissing('locations');
        $fit = RequestFit::level($offer, $points->pickup, $points->dropoff);
        $suggestedStop = $duringRide || $fit === FitLevel::Fits ? null : SuggestedStop::for($this->geo, $offer, $points->pickup, $points->dropoff);

        return compact('offer', 'input', 'trip', 'commitment', 'points', 'duringRide', 'kind', 'expiresAt', 'fit', 'suggestedStop');
    }

    /**
     * @param  array<string, mixed>  $leg
     */
    private function persist(User $passenger, array $leg, ?string $groupId, ?CarbonImmutable $expiresAt = null): SeatRequest
    {
        ['offer' => $offer, 'input' => $input, 'trip' => $trip, 'commitment' => $commitment, 'points' => $points, 'duringRide' => $duringRide, 'kind' => $kind] = $leg;

        $request = new SeatRequest;

        $request->fill([
            'passenger_user_id' => $passenger->id,
            'commute_offer_id' => $offer->id,
            'scheduled_trip_id' => $trip?->id,
            'commitment' => $commitment->value,
            'requested_days_mask' => $input['requestedDaysMask'] ?? null,
            'dates' => $commitment === SeatRequestCommitment::OneRide && ($input['dates'] ?? []) !== [] ? SearchCriteria::normaliseDates($input['dates']) : null,
            'seats' => $input['seats'] ?? 1,
            'meeting_preference' => $input['meetingPreference'] ?? MeetingPreference::forPickup($input['pickup'])->value,
            'custom_pickup_place_id' => $input['customPickupPlaceId'] ?? null,
            'intro_message' => $input['introMessage'] ?? null,
            'agreed_to_rules_at' => now(),
            'payment_type' => $input['paymentType'],
        ]);

        $request->forceFill($points->columns());

        $request->status = SeatRequestStatus::Pending->value;
        $request->kind = $kind->value;

        $request->requested_during_ride = $duringRide;
        $request->expires_at = $expiresAt ?? $leg['expiresAt'];
        $request->request_group_id = $groupId;
        $request->fit_level = $leg['fit']->value;
        $request->suggested_stop = $leg['suggestedStop'];
        $request->forceFill([
            'origin_lat' => $input['origin']['lat'] ?? null,
            'origin_lng' => $input['origin']['lng'] ?? null,
            'origin_label' => $input['origin']['label'] ?? null,
        ]);

        $request->save();

        return $request;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function deadline(CommuteOffer $offer, ?ScheduledTrip $trip, array $input, Coordinate $pickup): CarbonImmutable
    {
        $rules = AnswerDeadline::fromSettings();
        $now = CarbonImmutable::now();
        $first = FirstRideDay::find($this->geo, $offer, $trip, $input['requestedDaysMask'] ?? null, $pickup, $now, $rules->cutoffMinutes);

        return $first === null ? $now->addHours($rules->hours) : $rules->forRequest($now, $first->pickupAt);
    }

    /**
     * A trial request names a specific day; a recurring one asks about the pattern
     * and is seated day by day once accepted.
     */
    private function tripFor(CommuteOffer $offer, array $input, SeatRequestCommitment $commitment): ?ScheduledTrip
    {
        $dates = SearchCriteria::normaliseDates($input['dates'] ?? []);

        if ($commitment === SeatRequestCommitment::OneRide && $dates !== []) {
            return ScheduledTrip::query()
                ->where('commute_offer_id', $offer->id)
                ->whereIn('trip_date', $dates)
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now())
                ->orderByRaw('seats_taken >= seats_total')
                ->orderBy('departure_at')
                ->first()
                ?? throw DomainException::of(ErrorCode::ValidationFailed, fields: ['dates' => [__('validation.exists', ['attribute' => 'dates'])]]);
        }

        if (! isset($input['scheduledTripId'])) {
            if ($commitment === SeatRequestCommitment::OneRide) {
                // A trial with no day is not a request anybody can answer.
                throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                    'scheduledTripId' => [__('validation.required', ['attribute' => 'scheduledTripId'])],
                ]);
            }

            return null;
        }

        return ScheduledTrip::query()
            ->where('commute_offer_id', $offer->id)
            ->whereKey($input['scheduledTripId'])
            ->first()
            // 404-shaped: a trip id that belongs to another commute must not be
            // distinguishable from one that does not exist.
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /**
     * 🔴 The same eligibility rules the search applies — blocks in both directions,
     * trust level, driver still approved — asked of this one commute, and then the
     * audience.
     *
     * Shared with the search rather than reimplemented, because this endpoint takes
     * an id that may have arrived any way at all.
     */
    private function assertPassengerMayRide(User $passenger, CommuteOffer $offer): void
    {
        $allowed = HardFilters::applyEligibility(
            CommuteOffer::query()->whereKey($offer->id),
            $passenger,
        )->exists();

        if (! $allowed) {
            // 404, not 403: telling somebody a driver blocked that he did would be
            // the one thing the block exists to avoid.
            throw DomainException::of(ErrorCode::NotFound);
        }

        /*
         * 🔴 Women-only (Feature 03 C-11, BOOK-31). A 403 with its own code now, not the 404 it
         * used to be: the commute is shown to everybody, flagged `womenOnly`, so its existence is
         * no secret — and a clear answer beats a "not found" for something she is looking at.
         */
        if (! HardFilters::mayJoinAudience($passenger, $offer)) {
            // F1-2: a legacy `prefer_not_to_say` account is told what would change the answer —
            // the app asks Woman / Man and saves it with `PUT /account/profile/basic`.
            throw DomainException::of(
                ErrorCode::SeatRequestWomenOnly,
                fields: $passenger->gender === Gender::PreferNotToSay ? ['reason' => ['GENDER_NOT_SET']] : null,
            );
        }
    }

    /**
     * One open request per passenger per commute. A generated column plus a unique
     * index is what makes it true under a race; this gives an explanation.
     */
    private function assertNoOpenRequest(User $passenger, CommuteOffer $offer): void
    {
        RequestEligibility::endFinishedTrials($passenger, $offer);

        $exists = RequestEligibility::hasOpenRequest($passenger, $offer);

        if ($exists) {
            throw DomainException::of(ErrorCode::AlreadyRequested);
        }
    }

    /**
     * A recurring request may commit to fewer days than the commute runs — three
     * days a week out of five is a normal commitment. What it may not do is commit
     * to a day the commute does not run at all: that day can never be seated, so
     * accepting it would sell a promise nobody can keep.
     *
     * @param  array<string, mixed>  $input
     */
    private function assertDaysAreOffered(CommuteOffer $offer, array $input): void
    {
        $requested = $input['requestedDaysMask'] ?? null;

        if ($requested === null) {
            return;
        }

        $offered = $offer->schedule?->days_mask;

        // Bitwise: every day asked for, with the offered days removed. Anything
        // left is a day this commute does not run.
        if ($offered === null || ((int) $requested & ~$offered) !== 0) {
            throw DomainException::of(ErrorCode::RecurringDaysNotOffered, fields: [
                'requestedDaysMask' => [(string) ($offered ?? 0)],
            ]);
        }
    }
}
