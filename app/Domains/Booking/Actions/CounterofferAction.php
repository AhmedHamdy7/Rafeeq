<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\PointSource;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\PickupPointRequest;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\AnswerDeadline;
use App\Domains\Booking\Support\FirstRideDay;
use App\Domains\Booking\Support\RequestedPoints;
use App\Domains\Booking\Support\RequestGroup;
use App\Domains\Booking\Support\SeatGroupApproval;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Support\DriverCommission;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The driver's third answer to a seat request, and the passenger's answer back (Feature 03 v5 §2).
 *
 * > *"The driver must review them and explicitly **Accept**, **Reject**, or **Counteroffer** a
 * > different pickup/drop-off. A counteroffer requires passenger's explicit in-app acceptance; chat
 * > is not consent. Only after confirmation do the passenger's **agreed** pickup/drop-off become
 * > committed route stops."*
 *
 * 🔴 **"Chat is not consent" is the whole design, and it is why this is a structured exchange
 * rather than a conversation.** Two people can agree a street corner in a chat thread in ten
 * seconds, and nothing in the system would know: the itinerary would still send the driver to the
 * original point, the attendance geofence would still measure against it, and a dispute about a
 * missed pickup would be settled against a record that disagreed with what both of them remembered
 * agreeing. So the proposal is a row, the acceptance is a row, and the committed point only moves
 * when the second one exists.
 *
 * 🔴 **Accepting the counteroffer confirms the seat.** The driver proposed the place, so she has
 * already said yes on those terms — asking her to approve again would be asking the same question
 * twice and leaving the passenger waiting a second time for an answer that was given. But it runs
 * through {@see ApproveSeatRequestAction}, under its row lock, because the seat may be gone by then:
 * her counteroffer is a promise about a MEETING PLACE, never about a seat still being free.
 *
 * ⚠️ Separate from {@see PickupPointRequest}, which looks like the same
 * thing and is not. That is for somebody who already HAS a seat asking to be collected elsewhere,
 * with the driver countering. This is the driver countering a request that has no seat yet, on
 * either or both points, before anybody has agreed to anything.
 */
final readonly class CounterofferAction
{
    public function __construct(
        private GeoQueryEngine $geo,
        private ApproveSeatRequestGroupAction $groupApprove,
    ) {}

    /**
     * The driver proposes a different pickup, drop-off, or both.
     *
     * @param  array<string, mixed>  $input  validated upstream: `pickup` and/or `dropoff`, plus `note`
     */
    /**
     * @param  array<string, mixed>  $input
     * @return array{0: SeatRequest, 1: UndoToken}
     */
    public function propose(SeatRequest $request, User $driver, array $input): array
    {
        $legs = RequestGroup::legs($request);
        $request = $legs->first();

        foreach ($legs as $leg) {
            if ($leg->status !== SeatRequestStatus::Pending) {
                throw DomainException::of(ErrorCode::SeatRequestNotPending);
            }
        }

        /*
         * Pending only.
         *
         * Not a waitlisted request: she is on a list because there was no seat, and countering her
         * meeting point would answer a question nobody asked while leaving her on the list. When a
         * seat frees she is offered it on the terms already recorded — and the driver can counter
         * then, because the request goes back through this path only while it is pending.
         */
        if ($request->status !== SeatRequestStatus::Pending) {
            throw DomainException::of(ErrorCode::SeatRequestNotPending);
        }

        CommuteGuards::assertCommuteNotPaused($request->commute_offer_id);

        // Offering a new rider a seat is taking a new rider (PAY-12), so the Friday deadline
        // applies here as on a plain approval.
        DriverCommission::assertNotOverdue($driver->getKey());

        $offer = $request->commuteOffer;

        if (! $offer instanceof CommuteOffer) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $offer->loadMissing('locations');

        /*
         * The pair she is actually proposing: whichever point she named, plus the passenger's own
         * for the other end.
         *
         * 🔴 Validated as a PAIR, not as one new point. A driver moving only the drop-off can still
         * produce a journey that runs backwards or a detour past her own limit, because what makes
         * a pair workable is the relationship between the two — and the passenger's existing point
         * is half of it.
         */
        [$pickup, $pickupLabel, $pickupMoved] = $this->proposedPoint(
            $offer, $input['pickup'] ?? null, CommuteLocationType::Pickup,
            new Coordinate((float) $request->requested_pickup_lat, (float) $request->requested_pickup_lng),
            $request->requested_pickup_label,
        );

        [$dropoff, $dropoffLabel, $dropoffMoved] = $this->proposedPoint(
            $offer, $input['dropoff'] ?? null, CommuteLocationType::Dropoff,
            new Coordinate((float) $request->requested_dropoff_lat, (float) $request->requested_dropoff_lng),
            $request->requested_dropoff_label,
        );

        if (! $pickupMoved && ! $dropoffMoved) {
            /*
             * Nothing was actually moved — she named the points the passenger already asked for.
             * Refused rather than recorded, because a counteroffer the passenger has to accept in
             * order to get exactly what she requested is a round trip that changes nothing and
             * costs her a decision.
             */
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'pickup' => [__('validation.custom.counteroffer.required')],
            ]);
        }

        RequestedPoints::assertUsablePair($this->geo, $offer, $pickup, $dropoff);
        $pickupArea = $pickupMoved ? RequestedPoints::area($offer, $input['pickup'], $input['pickup']['suggestionId'] ?? null, $pickup) : [];
        $dropoffArea = $dropoffMoved ? RequestedPoints::area($offer, $input['dropoff'], $input['dropoff']['suggestionId'] ?? null, $dropoff) : [];

        $rules = AnswerDeadline::fromSettings();
        $now = CarbonImmutable::now();
        $first = FirstRideDay::find($this->geo, $offer, $request->scheduledTrip, $request->requested_days_mask, $pickup, $now, $rules->cutoffMinutes);
        $answerBy = $first === null ? $now->addHours($rules->hours) : $rules->forAnswer($now, $first->pickupAt);

        return DB::transaction(fn (): array => Undo::run($driver, UndoableAction::SeatRequestCounteroffer, function () use ($legs, $request, $driver, $input, $pickup, $pickupLabel, $pickupMoved, $dropoff, $dropoffLabel, $dropoffMoved, $pickupArea, $dropoffArea, $answerBy): array {
            $previous = $legs->map(fn (SeatRequest $leg): array => [
                'seatRequestId' => (string) $leg->id,
                'expiresAt' => $leg->expires_at?->toIso8601String(),
                'respondedBy' => $leg->responded_by,
                'respondedAt' => $leg->responded_at?->toIso8601String(),
            ])->all();

            $request->forceFill([
                'status' => SeatRequestStatus::Counteroffered->value,
                'responded_by' => $driver->id,
                'responded_at' => now(),
                'counteroffered_at' => now(),
                'counteroffered_by' => $driver->id,
                'counteroffer_note' => $input['note'] ?? null,
                'counteroffer_allow_keep' => (bool) ($input['allowKeep'] ?? false),
                'counteroffer_answered_at' => null,

                /*
                 * Only the point she actually moved is recorded. Writing both would make a
                 * counteroffer that touched the drop-off look as though the pickup had been
                 * renegotiated too, and the passenger would be asked to re-agree to her own choice.
                 */
                'counteroffer_pickup_point' => $pickupMoved ? $pickup : null,
                'counteroffer_pickup_lat' => $pickupMoved ? $pickup->lat : null,
                'counteroffer_pickup_lng' => $pickupMoved ? $pickup->lng : null,
                'counteroffer_pickup_label' => $pickupMoved ? $pickupLabel : null,

                'counteroffer_dropoff_point' => $dropoffMoved ? $dropoff : null,
                'counteroffer_dropoff_lat' => $dropoffMoved ? $dropoff->lat : null,
                'counteroffer_dropoff_lng' => $dropoffMoved ? $dropoff->lng : null,
                'counteroffer_dropoff_label' => $dropoffMoved ? $dropoffLabel : null,
                'counteroffer_pickup_google_place_id' => $pickupArea['google_place_id'] ?? null,
                'counteroffer_pickup_area_id' => $pickupArea['area_id'] ?? null,
                'counteroffer_dropoff_google_place_id' => $dropoffArea['google_place_id'] ?? null,
                'counteroffer_dropoff_area_id' => $dropoffArea['area_id'] ?? null,

                'expires_at' => $answerBy,
            ])->save();

            foreach ($legs->slice(1) as $leg) {
                $leg->forceFill([
                    'status' => SeatRequestStatus::Counteroffered->value,
                    'responded_by' => $driver->id,
                    'responded_at' => now(),
                    'counteroffered_at' => now(),
                    'counteroffered_by' => $driver->id,
                    'counteroffer_answered_at' => null,
                    'expires_at' => $answerBy,
                ])->save();
            }

            Notifier::send($request->passenger, NotificationType::PickupSuggested, params: [
                'name' => $driver->public_first_name,
            ], data: [
                'seatRequestId' => $request->id,
                ...($request->request_group_id === null ? [] : ['requestGroupId' => $request->request_group_id]),
                'commuteId' => $request->commute_offer_id,
                'allowKeep' => $request->counteroffer_allow_keep ? '1' : '0',
            ], dedupeKey: 'pickup_suggested:'.RequestGroup::key($request).':'.$request->counteroffered_at?->getTimestamp());

            $changes = new CardChanges;

            foreach ($legs as $leg) {
                $changes->add((string) $leg->passenger_user_id, CardKind::SeatRequest, (string) $leg->id)
                    ->add((string) $driver->id, CardKind::SeatRequest, (string) $leg->id);
            }

            $changes->flush();

            return [$request, ['legs' => $previous]];
        }));
    }

    public function accept(SeatRequest $request, User $passenger): SeatGroupApproval
    {
        return $this->book($request, $passenger, moveToSuggestion: true);
    }

    public function keep(SeatRequest $request, User $passenger): SeatGroupApproval
    {
        return $this->book($request, $passenger, moveToSuggestion: false);
    }

    public function decline(SeatRequest $request, User $passenger): SeatRequest
    {
        $legs = RequestGroup::legs($request);
        $suggested = $this->suggestedLeg($legs, $passenger);

        return DB::transaction(function () use ($legs, $suggested, $passenger): SeatRequest {
            $changes = new CardChanges;

            foreach ($legs as $leg) {
                $leg->forceFill([
                    'status' => SeatRequestStatus::CounterofferDeclined->value,
                    'counteroffer_answered_at' => now(),
                ])->save();

                $changes->add((string) $passenger->id, CardKind::SeatRequest, (string) $leg->id)
                    ->add($suggested->counteroffered_by === null ? null : (string) $suggested->counteroffered_by, CardKind::SeatRequest, (string) $leg->id);
            }

            $this->tellDriver($suggested, $passenger, 'declined');
            $changes->flush();

            return $suggested;
        });
    }

    private function book(SeatRequest $request, User $passenger, bool $moveToSuggestion): SeatGroupApproval
    {
        $legs = RequestGroup::legs($request);
        $suggested = $this->suggestedLeg($legs, $passenger);

        if (! $moveToSuggestion && ! $suggested->counteroffer_allow_keep) {
            throw DomainException::of(ErrorCode::KeepNotAllowed);
        }

        $driver = $suggested->counterofferedBy ?? throw DomainException::of(ErrorCode::NotFound);

        return DB::transaction(function () use ($legs, $suggested, $passenger, $driver, $moveToSuggestion): SeatGroupApproval {
            foreach ($legs as $leg) {
                $leg->forceFill([
                    'counteroffer_answered_at' => now(),
                    'status' => SeatRequestStatus::Pending->value,
                    ...($moveToSuggestion && $leg->is($suggested) ? $this->movedPoints($leg) : []),
                ])->save();
            }

            $approval = $this->groupApprove->approveLegs($suggested->refresh(), $driver, driverDecides: false);

            $this->tellDriver($suggested, $passenger, $moveToSuggestion ? 'accepted' : 'kept');

            return $approval;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function movedPoints(SeatRequest $request): array
    {
        $moved = [];

        foreach (['pickup', 'dropoff'] as $kind) {
            if ($request->{"counteroffer_{$kind}_lat"} === null) {
                continue;
            }

            $moved["requested_{$kind}_point"] = new Coordinate(
                (float) $request->{"counteroffer_{$kind}_lat"},
                (float) $request->{"counteroffer_{$kind}_lng"},
            );
            $moved["requested_{$kind}_lat"] = $request->{"counteroffer_{$kind}_lat"};
            $moved["requested_{$kind}_lng"] = $request->{"counteroffer_{$kind}_lng"};
            $moved["requested_{$kind}_label"] = $request->{"counteroffer_{$kind}_label"};
            $moved["requested_{$kind}_google_place_id"] = $request->{"counteroffer_{$kind}_google_place_id"};
            $moved["requested_{$kind}_area_id"] = $request->{"counteroffer_{$kind}_area_id"};
            $moved["requested_{$kind}_source"] = PointSource::DriverCounteroffer->value;
            $moved["requested_{$kind}_suggestion_id"] = null;
        }

        return $moved;
    }

    private function tellDriver(SeatRequest $request, User $passenger, string $choice): void
    {
        if ($request->counterofferedBy === null) {
            return;
        }

        $stop = match ($choice) {
            'accepted' => $request->counteroffer_pickup_label ?? $request->requested_pickup_label,
            default => $request->requested_pickup_label,
        };

        Notifier::send($request->counterofferedBy, NotificationType::SeatCounterofferAnswered, params: [
            'name' => $passenger->public_first_name,
            'stop' => (string) $stop,
        ], data: [
            'seatRequestId' => $request->id,
            ...($request->request_group_id === null ? [] : ['requestGroupId' => $request->request_group_id]),
            'commuteId' => $request->commute_offer_id,
            'choice' => $choice,
            'stopLabel' => $stop,
        ], wording: "seat_counteroffer_answered_{$choice}", dedupeKey: 'seat_counteroffer_answered:'.RequestGroup::key($request).':'.$request->counteroffered_at?->getTimestamp());
    }

    /**
     * @param  Collection<int, SeatRequest>  $legs
     */
    private function suggestedLeg(Collection $legs, User $passenger): SeatRequest
    {
        $suggested = $legs->first();
        $this->assertHerOwnLiveCounteroffer($suggested, $passenger);

        foreach ($legs as $leg) {
            if ($leg->status !== SeatRequestStatus::Counteroffered) {
                throw DomainException::of(ErrorCode::SeatRequestNotPending);
            }
        }

        return $suggested;
    }

    /**
     * One proposed end: the driver's new point, or the passenger's existing one if she left it.
     *
     * @param  array<string, mixed>|null  $input
     * @return array{0: Coordinate, 1: string|null, 2: bool} point, label, and whether it moved
     */
    private function proposedPoint(
        CommuteOffer $offer,
        ?array $input,
        CommuteLocationType $kind,
        Coordinate $current,
        ?string $currentLabel,
    ): array {
        if ($input === null) {
            return [$current, $currentLabel, false];
        }

        if (isset($input['suggestionId'])) {
            /*
             * 🔒 Among THIS commute's advertised stops of THIS kind. A driver cannot counteroffer
             * with somebody else's suggestion id, and her own start and end are excluded by the
             * type filter — v5 §1 keeps those as her journey's endpoints rather than meeting
             * places she has offered.
             */
            $suggestion = $offer->locations
                ->where('type', $kind)
                ->firstWhere('id', $input['suggestionId']);

            if ($suggestion === null) {
                throw DomainException::of(ErrorCode::SeatRequestSuggestionUnknown, fields: [
                    $kind->value => [(string) $input['suggestionId']],
                ]);
            }

            return [
                new Coordinate((float) $suggestion->lat, (float) $suggestion->lng),
                $input['label'] ?? $suggestion->address,
                true,
            ];
        }

        $proposed = new Coordinate((float) $input['lat'], (float) $input['lng']);

        /*
         * "Moved" is measured, not assumed from the field being present. A client that echoes the
         * passenger's own coordinates back — a map screen that opened on her pin and was submitted
         * untouched — must not create a counteroffer that asks her to agree to what she already
         * asked for.
         */
        $moved = ! $this->geo->distanceMeters($current, $proposed)
            ->isWithin(Distance::fromMetres(50));

        return [$proposed, $input['label'] ?? null, $moved];
    }

    /**
     * 🔒 Hers, and still open. A 404 for anybody else's request rather than a 403, because a 403
     * would confirm the id exists — and a seat request names who is trying to ride with whom.
     */
    private function assertHerOwnLiveCounteroffer(SeatRequest $request, User $passenger): void
    {
        if ($request->passenger_user_id !== $passenger->id) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if ($request->status !== SeatRequestStatus::Counteroffered) {
            throw DomainException::of(ErrorCode::SeatRequestNotPending);
        }

        if ($request->expires_at !== null && $request->expires_at->isPast()) {
            // Answered too late. Refused rather than honoured, because the driver's offer of a
            // place was open for a stated time and she may have filled the seat since.
            throw DomainException::of(ErrorCode::SeatRequestNotPending);
        }
    }
}
