<?php

namespace App\Http\Controllers\Api\V1\Booking;

use App\Domains\Booking\Actions\ApproveSeatRequestGroupAction;
use App\Domains\Booking\Actions\CounterofferAction;
use App\Domains\Booking\Actions\MarkSeatRequestSeenAction;
use App\Domains\Booking\Actions\RequestSeatAction;
use App\Domains\Booking\Actions\RespondToSeatRequestAction;
use App\Domains\Booking\Actions\SetStandbyAvailabilityAction;
use App\Domains\Booking\Actions\UpdateSeatRequestPointsAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\AutoBookSuggestion;
use App\Domains\Booking\Support\BookingRules;
use App\Domains\Booking\Support\CounterofferOptions;
use App\Domains\Booking\Support\DriverInbox;
use App\Domains\Booking\Support\OtherConfirmedCommutes;
use App\Domains\Booking\Support\RequestRouteImpact;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Matching\Actions\SuggestAlternativesAction;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Booking\CounterofferSeatRequestRequest;
use App\Http\Requests\Booking\ListSeatRequestsRequest;
use App\Http\Requests\Booking\RejectSeatRequestRequest;
use App\Http\Requests\Booking\RequestSeatRequest;
use App\Http\Requests\Booking\SetStandbyAvailabilityRequest;
use App\Http\Requests\Booking\UpdateSeatRequestPointsRequest;
use App\Http\Resources\SeatApprovalResource;
use App\Http\Resources\SeatRequestResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SeatRequestController extends Controller
{
    /**
     * POST /v1/commutes/{commute}/seat-requests — asking a driver for a seat, or to join
     * his waiting list.
     *
     * Rafeeq does not book directly: the driver decides who rides with them, so
     * this creates a question rather than a reservation. On a full day — or at a time
     * she already rides with somebody else — it is a waiting-list application
     * (`kind: waitlist_application`, Feature 03 R-1), never a refusal. Either way it is
     * `PENDING` until the driver answers, and it never expires (R-4).
     */
    #[ApiErrors(
        ErrorCode::RulesNotAgreed,
        ErrorCode::RequestTooLate,
        ErrorCode::ReturnNotLinked,
        ErrorCode::AlreadyRequested,
        ErrorCode::AlreadyBooked,
        ErrorCode::SeatUnavailable,
        ErrorCode::BookingDeadlinePassed,
        ErrorCode::CannotBookOwnCommute,
        // A women-only commute, and the account's gender is not `woman` (Feature 03 C-11).
        ErrorCode::SeatRequestWomenOnly,
        ErrorCode::RecurringDaysNotOffered,
        // P-4: `paymentType: online` while the beta is cash only.
        ErrorCode::PaymentTypeNotAvailable,
        // PAY-46: she is suspended for debt; `error.fields.amountOwedPiastres` is what she owes.
        ErrorCode::RidingSuspendedForDebt,
        ErrorCode::CommuteNotTakingRequests,
        /*
         * Asking a car that is already moving (Feature 03 v5 §148). `error.fields.reachability`
         * says which: the car has passed her, the detour no longer fits before the promised
         * arrival, or nothing can place the car at all.
         */
        ErrorCode::PickupUnreachable,
        /*
         * Her two required points can each be refused (Feature 03 v5 §2): the same place twice,
         * the wrong way round for this commute, a suggestion this commute does not advertise, or a
         * pair that together takes the driver further out of her way than she agreed to.
         */
        ErrorCode::SeatRequestPointsSame,
        ErrorCode::SeatRequestPointsOutOfOrder,
        ErrorCode::SeatRequestSuggestionUnknown,
        ErrorCode::PickupDetourTooLong,
        ErrorCode::PickupNotOnCommute,
        ErrorCode::NotFound,
    )]
    public function store(RequestSeatRequest $request, string $commute, RequestSeatAction $action, SuggestAlternativesAction $alternatives): JsonResponse
    {
        // Looked up without any ownership scope: anyone may ask about a published
        // commute. Whether THIS person may is decided by the Action, using the same
        // eligibility rules as the search.
        $offer = CommuteOffer::query()->whereKey($commute)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $data = $request->validated();

        if (! empty($data['alternativeForBookingId'])) {
            $data = [...$this->alternativePoints($request, (string) $data['alternativeForBookingId'], $alternatives), ...$data];
        }

        unset($data['alternativeForBookingId']);

        $outcome = $action->execute($request->user(), $offer, $data);

        if ($outcome->approval !== null) {
            return ApiResponse::success(new SeatApprovalResource($outcome->approval), status: 201);
        }

        return ApiResponse::success(new SeatRequestResource($outcome->request), status: 201);
    }

    /**
     * @return array{pickup: array<string, mixed>, dropoff: array<string, mixed>}
     */
    private function alternativePoints(Request $request, string $bookingId, SuggestAlternativesAction $alternatives): array
    {
        $booking = Booking::query()
            ->whereKey($bookingId)
            ->where('passenger_user_id', $request->user()->id)
            ->whereNot('status', BookingStatus::Completed->value)
            ->first();

        $points = $booking === null ? null : $alternatives->requestPoints($booking);

        if ($points === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'alternativeForBookingId' => [__('validation.exists', ['attribute' => 'alternativeForBookingId'])],
            ]);
        }

        return $points;
    }

    /**
     * GET /v1/seat-requests — the caller's own requests, as a passenger.
     *
     * `?status=PENDING,COUNTEROFFERED` narrows it to those statuses (TRIPS-14), so each Trips tab
     * asks for its own page and `meta.hasMore` describes the list it shows.
     */
    public function index(ListSeatRequestsRequest $request): JsonResponse
    {
        $statuses = $request->statuses();

        $requests = SeatRequest::query()
            ->where('passenger_user_id', $request->user()->id)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            // The commute summary and times her screens draw (DISCOVER-13), once for the page.
            ->with(SeatRequestResource::passengerRelations())
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(ApiResponse::perPage($request));

        return ApiResponse::paginated($requests, SeatRequestResource::collection($requests->items()));
    }

    /**
     * GET /v1/seat-requests/{seatRequest} — one of the caller's own requests, as a passenger, in the
     * same shape as a row of `GET /v1/seat-requests`. Anybody else's is a 404.
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request, string $seatRequest): JsonResponse
    {
        $hers = SeatRequest::query()
            ->whereKey($seatRequest)
            ->where('passenger_user_id', $request->user()->id)
            ->with(SeatRequestResource::passengerRelations())
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success((new SeatRequestResource($hers))->withAlternatives());
    }

    /**
     * GET /v1/driver/seat-requests — requests waiting for the caller's answer, as a
     * driver.
     *
     * Each row carries the passenger's state (Feature 03 R-2, BOOK-34): `kind` — a seat request
     * or an application to join the waiting list — and `hasOtherConfirmedCommute`.
     */
    public function inbox(ListSeatRequestsRequest $request, RequestRouteImpact $impact): JsonResponse
    {
        $statuses = $request->statuses();
        $mine = CommuteOffer::query()->where('driver_profile_id', $request->user()->id)->select('id');
        $answered = DriverInbox::ANSWERED;
        $cutoff = now()->subDays(BookingRules::answeredListDays());

        $requests = SeatRequest::query()
            ->whereIn('commute_offer_id', $mine)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->where(fn ($query) => $query->whereNotIn('status', $answered)->orWhere('updated_at', '>=', $cutoff))
            ->with(SeatRequestResource::driverRelations())
            ->when(
                $request->sortsBest(),
                fn ($query) => $query
                    ->orderByRaw('fit_level = ? desc', [FitLevel::Fits->value])
                    ->orderByRaw('expires_at is null')
                    ->orderBy('expires_at'),
                fn ($query) => $query->latest('created_at'),
            )
            ->orderByDesc('id')
            ->paginate(ApiResponse::perPage($request));

        $elsewhere = OtherConfirmedCommutes::forPassengers(
            collect($requests->items())->pluck('passenger_user_id'),
        );

        $rows = SeatRequestResource::collection($requests->items());

        foreach ($rows->collection as $row) {
            $row->withPassengerState(OtherConfirmedCommutes::elsewhere(
                $elsewhere,
                $row->resource->passenger_user_id,
                $row->resource->commute_offer_id,
            ));

            $row->asDriverRow($row->resource->status === SeatRequestStatus::Pending
                ? $impact->for($row->resource, $row->dayInView())
                : null);
        }

        return ApiResponse::paginated($requests, $rows, [
            'counts' => DriverInbox::counts((string) $request->user()->id),
            'autoBookSuggestion' => AutoBookSuggestion::forDriver((string) $request->user()->id),
        ]);
    }

    /**
     * GET /v1/driver/seat-requests/{seatRequest} — one request on the caller's own commute, in the
     * same shape as a row of `GET /v1/driver/seat-requests`. Anybody else's is a 404.
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function driverShow(Request $request, string $seatRequest, RequestRouteImpact $impact): JsonResponse
    {
        $mine = $this->forMyCommute($request, $seatRequest);
        $mine->load(SeatRequestResource::driverRelations());

        $elsewhere = OtherConfirmedCommutes::forPassengers(collect([$mine->passenger_user_id]));
        $row = new SeatRequestResource($mine);

        $row->withPassengerState(OtherConfirmedCommutes::elsewhere($elsewhere, $mine->passenger_user_id, $mine->commute_offer_id));
        $row->asDriverRow($mine->status === SeatRequestStatus::Pending ? $impact->for($mine, $row->dayInView()) : null);

        return ApiResponse::success($row);
    }

    /**
     * POST /v1/driver/seat-requests/{seatRequest}/approve — seats the passenger.
     *
     * The most concurrency-sensitive operation in the system: the trip row is
     * locked before its seat count is read, so two approvals on the last seat
     * cannot both succeed.
     *
     * One endpoint for both kinds of request. A trial produces one booking; a
     * recurring request produces one for every committed day in the horizon, and
     * names the days it could not seat rather than leaving the driver to find out
     * later.
     */
    #[ApiErrors(
        ErrorCode::SeatRequestGrouped,
        ErrorCode::SeatUnavailable,
        ErrorCode::SeatRequestNotPending,
        ErrorCode::AlreadyBooked,
        ErrorCode::BookingDeadlinePassed,
        /*
         * Inside the 16-hour lock, a rider whose stops would land the run past the arrival the
         * people on board were promised is refused rather than carried (v5: "New bookings after
         * lock only when compatible with frozen commitments").
         */
        ErrorCode::BookingBreaksFrozenPromise,
        ErrorCode::BookingMovesFrozenPickup,
        // Last week's commission is unpaid past its Friday: no new riders until it is (PAY-12).
        ErrorCode::DriverCommissionOverdue,
        ErrorCode::CommutePaused,
        ErrorCode::CommuteNotTakingRequests,
        ErrorCode::NotFound,
    )]
    public function approve(Request $request, string $seatRequest, ApproveSeatRequestGroupAction $action): JsonResponse
    {
        $mine = $this->forMyCommute($request, $seatRequest);

        if ($mine->request_group_id !== null) {
            throw DomainException::of(ErrorCode::SeatRequestGrouped, fields: ['requestGroupId' => [(string) $mine->request_group_id]]);
        }

        [$approval, $undo] = $action->execute($mine, $request->user());

        return ApiResponse::success(new SeatApprovalResource($approval), status: 201, meta: ['undo' => $undo->toUndo()]);
    }

    #[ApiErrors(
        ErrorCode::SeatUnavailable,
        ErrorCode::SeatRequestNotPending,
        ErrorCode::AlreadyBooked,
        ErrorCode::BookingDeadlinePassed,
        ErrorCode::BookingBreaksFrozenPromise,
        ErrorCode::BookingMovesFrozenPickup,
        ErrorCode::DriverCommissionOverdue,
        ErrorCode::CommutePaused,
        ErrorCode::CommuteNotTakingRequests,
        ErrorCode::NotFound,
    )]
    public function approveGroup(Request $request, string $group, ApproveSeatRequestGroupAction $action): JsonResponse
    {
        [$approval, $undo] = $action->execute($this->groupLeg($request, $group), $request->user());

        return ApiResponse::success(new SeatApprovalResource($approval), status: 201, meta: ['undo' => $undo->toUndo()]);
    }

    #[ApiErrors(ErrorCode::SeatRequestNotPending, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function rejectGroup(RejectSeatRequestRequest $request, string $group, RespondToSeatRequestAction $action): JsonResponse
    {
        [$rejected, $undo] = $action->reject($this->groupLeg($request, $group), $request->user(), $request->reason(), $request->validated('note'));

        return ApiResponse::success(new SeatRequestResource($rejected), meta: ['undo' => $undo->toUndo()]);
    }

    /**
     * POST /v1/driver/seat-requests/{seatRequest}/reject.
     */
    #[ApiErrors(ErrorCode::SeatRequestNotPending, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function reject(RejectSeatRequestRequest $request, string $seatRequest, RespondToSeatRequestAction $action): JsonResponse
    {
        [$rejected, $undo] = $action->reject(
            $this->forMyCommute($request, $seatRequest),
            $request->user(),
            $request->reason(),
            $request->validated('note'),
        );

        return ApiResponse::success(new SeatRequestResource($rejected), meta: ['undo' => $undo->toUndo()]);
    }

    /**
     * POST /v1/driver/seat-requests/{seatRequest}/waitlist — screen 28's third button.
     *
     * "I would take you, but not this week." Without it the driver's only alternative to
     * yes was no, so a full week meant refusing somebody they had already judged suitable.
     */
    #[ApiErrors(ErrorCode::SeatRequestNotPending, ErrorCode::WaitlistFull, ErrorCode::CommutePaused, ErrorCode::CommuteNotTakingRequests, ErrorCode::NotFound)]
    public function waitlist(Request $request, string $seatRequest, RespondToSeatRequestAction $action): JsonResponse
    {
        $parked = $action->waitlist(
            $this->forMyCommute($request, $seatRequest),
            $request->user(),
            $request->input('note'),
        );

        return ApiResponse::success(new SeatRequestResource($parked));
    }

    /**
     * POST /v1/driver/seat-requests/{seatRequest}/counteroffer — the driver's third answer.
     *
     * 🔴 Not an approval and not a refusal: "I can take you, from somewhere else." Feature 03 v5 §2
     * makes this one of the driver's three explicit answers, and makes the passenger's acceptance a
     * structured act — *"chat is not consent"*. Nothing about the agreed meeting point moves until
     * she accepts.
     *
     * Either point, or both. The pair is judged by the same rules as a passenger's own: two
     * different places, the right way round for the commute, and inside the detour limit the driver
     * herself set.
     */
    #[ApiErrors(
        ErrorCode::SeatRequestNotPending,
        ErrorCode::SeatRequestPointsSame,
        ErrorCode::SeatRequestPointsOutOfOrder,
        ErrorCode::SeatRequestSuggestionUnknown,
        ErrorCode::PickupDetourTooLong,
        ErrorCode::PickupNotOnCommute,
        ErrorCode::DriverCommissionOverdue,
        ErrorCode::CommutePaused,
        ErrorCode::CommuteNotTakingRequests,
        ErrorCode::NotFound,
    )]
    public function counteroffer(
        CounterofferSeatRequestRequest $request,
        string $seatRequest,
        CounterofferAction $action,
    ): JsonResponse {
        [$countered, $undo] = $action->propose(
            $this->forMyCommute($request, $seatRequest),
            $request->user(),
            $request->validated(),
        );

        return ApiResponse::success(new SeatRequestResource($countered->load(SeatRequestResource::driverRelations())), meta: ['undo' => $undo->toUndo()]);
    }

    /**
     * POST /v1/seat-requests/{seatRequest}/counteroffer/accept — the passenger agreeing to it.
     *
     * 🔴 This confirms the seat. The driver proposed the place, so she has already said yes on
     * those terms, and asking her again would leave the passenger waiting a second time for an
     * answer that was given. It still runs through the locked approval, because the counteroffer
     * promised a MEETING PLACE and never that a seat would still be free — so `SEAT_UNAVAILABLE`
     * is a real outcome here.
     */
    #[ApiErrors(
        ErrorCode::SeatRequestNotPending,
        ErrorCode::SeatUnavailable,
        ErrorCode::AlreadyBooked,
        ErrorCode::BookingDeadlinePassed,
        ErrorCode::BookingBreaksFrozenPromise,
        ErrorCode::BookingMovesFrozenPickup,
        ErrorCode::NotFound,
    )]
    public function acceptCounteroffer(Request $request, string $seatRequest, CounterofferAction $action): JsonResponse
    {
        $approval = $action->accept($this->mine($request, $seatRequest), $request->user());

        return ApiResponse::success(new SeatApprovalResource($approval), status: 201);
    }

    #[ApiErrors(
        ErrorCode::KeepNotAllowed,
        ErrorCode::SeatRequestNotPending,
        ErrorCode::SeatUnavailable,
        ErrorCode::AlreadyBooked,
        ErrorCode::BookingDeadlinePassed,
        ErrorCode::BookingBreaksFrozenPromise,
        ErrorCode::BookingMovesFrozenPickup,
        ErrorCode::NotFound,
    )]
    public function keepCounteroffer(Request $request, string $seatRequest, CounterofferAction $action): JsonResponse
    {
        $approval = $action->keep($this->mine($request, $seatRequest), $request->user());

        return ApiResponse::success(new SeatApprovalResource($approval), status: 201);
    }

    /**
     * POST /v1/seat-requests/{seatRequest}/counteroffer/decline — the passenger refusing it.
     *
     * Closes the conversation with its own status, so the refusal lands on neither person's record
     * as something they did not do. See {@see SeatRequestStatus}.
     */
    #[ApiErrors(ErrorCode::SeatRequestNotPending, ErrorCode::NotFound)]
    public function declineCounteroffer(Request $request, string $seatRequest, CounterofferAction $action): JsonResponse
    {
        $declined = $action->decline($this->mine($request, $seatRequest), $request->user());

        return ApiResponse::success(new SeatRequestResource($declined));
    }

    /**
     * PATCH /v1/seat-requests/{seatRequest}/availability — "I can't ride today".
     *
     * ⚠️ v5 proposes this at `PATCH /waiting-list-memberships/{id}/availability`. There is no such
     * resource here: a waiting-list membership **is** a seat request the driver answered with
     * `Waitlist`, and the id a client holds is that request's. A second path onto one row would
     * have the mobile team guessing which id belongs to which URL — and v5 itself asks us to
     * "reuse compatible conventions, do not duplicate APIs".
     *
     * It governs **today only** and nothing else. Her membership, her position and every other day
     * she is waiting for are untouched, there is no penalty, and tomorrow the switch is clear again
     * without anybody sending anything.
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function seen(Request $request, string $seatRequest, MarkSeatRequestSeenAction $action): JsonResponse
    {
        return ApiResponse::success(new SeatRequestResource($action->execute($this->mine($request, $seatRequest))));
    }

    #[ApiErrors(ErrorCode::SeatRequestNotWaitlisted, ErrorCode::NotFound)]
    public function availability(
        SetStandbyAvailabilityRequest $request,
        string $seatRequest,
        SetStandbyAvailabilityAction $action,
    ): JsonResponse {
        $updated = $action->execute(
            $this->mine($request, $seatRequest),
            (bool) $request->validated('available'),
        );

        return ApiResponse::success(new SeatRequestResource($updated));
    }

    #[ApiErrors(
        ErrorCode::SeatRequestNotPending,
        ErrorCode::PickupDetourTooLong,
        ErrorCode::PickupNotOnCommute,
        ErrorCode::NotFound,
    )]
    public function updatePoints(
        UpdateSeatRequestPointsRequest $request,
        string $seatRequest,
        UpdateSeatRequestPointsAction $action,
    ): JsonResponse {
        $updated = $action->execute($this->mine($request, $seatRequest), $request->validated());

        return ApiResponse::success(new SeatRequestResource($updated->load(SeatRequestResource::passengerRelations())));
    }

    /**
     * DELETE /v1/seat-requests/{seatRequest} — the passenger withdrawing.
     *
     * Withdrawn rather than rejected, so a driver's refusal rate is not inflated by
     * requests they never saw.
     */
    #[ApiErrors(ErrorCode::SeatRequestNotPending, ErrorCode::NotFound)]
    public function withdraw(Request $request, string $seatRequest, RespondToSeatRequestAction $action): JsonResponse
    {
        $mine = SeatRequest::query()
            ->where('passenger_user_id', $request->user()->id)
            ->whereKey($seatRequest)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(new SeatRequestResource($action->withdraw($mine)));
    }

    /**
     * The caller's OWN request, as a passenger. 404 for anybody else's, for the same reason as
     * below: a 403 would confirm the id exists, and a seat request names who wants to ride with
     * whom.
     */
    private function mine(Request $request, string $seatRequestId): SeatRequest
    {
        return SeatRequest::query()
            ->whereKey($seatRequestId)
            ->where('passenger_user_id', $request->user()->id)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /**
     * A request on one of the caller's OWN commutes. 404 for anybody else's — a 403
     * would confirm the id exists (Bible §6, IDOR).
     */
    #[ApiErrors(ErrorCode::SeatRequestNotPending, ErrorCode::NotFound)]
    public function counterofferOptions(Request $request, string $seatRequest, CounterofferOptions $options): JsonResponse
    {
        $pending = $this->forMyCommute($request, $seatRequest);
        $pending->load(SeatRequestResource::driverRelations());

        return ApiResponse::success($options->for($pending, (new SeatRequestResource($pending))->dayInView()));
    }

    private function groupLeg(Request $request, string $groupId): SeatRequest
    {
        return SeatRequest::query()
            ->where('request_group_id', $groupId)
            ->whereIn('commute_offer_id', CommuteOffer::query()
                ->where('driver_profile_id', $request->user()->id)
                ->select('id'))
            ->orderBy('id')
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function forMyCommute(Request $request, string $seatRequestId): SeatRequest
    {
        return SeatRequest::query()
            ->whereKey($seatRequestId)
            ->whereIn('commute_offer_id', CommuteOffer::query()
                ->where('driver_profile_id', $request->user()->id)
                ->select('id'))
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
