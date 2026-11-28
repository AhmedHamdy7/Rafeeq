<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Booking\Actions\DisplaceConfirmedBookingsAction;
use App\Domains\Commute\Actions\ChangeCommuteSeatsAction;
use App\Domains\Commute\Actions\ChangeCommuteStatusAction;
use App\Domains\Commute\Actions\CommuteState;
use App\Domains\Commute\Actions\CreateCommuteOfferAction;
use App\Domains\Commute\Actions\DuplicateCommuteOfferAction;
use App\Domains\Commute\Actions\PublishCommuteOfferAction;
use App\Domains\Commute\Actions\ReviseCommuteOfferAction;
use App\Domains\Commute\Actions\SaveCommuteRouteAction;
use App\Domains\Commute\Actions\SaveCommuteScheduleAction;
use App\Domains\Commute\Enums\CommuteAudience;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\CommuteOperationReason;
use App\Domains\Commute\Enums\CommuteRuleKey;
use App\Domains\Commute\Enums\CommuteType;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteDefaults;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Commute\Support\SeatPricing;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\DrawableRoad;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Identity\Enums\Capability;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Support\VerificationCentre;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Commute\CancelPreviewRequest;
use App\Http\Requests\Commute\ChangeCommuteSeatsRequest;
use App\Http\Requests\Commute\ListCommutesRequest;
use App\Http\Requests\Commute\ReviseCommuteRequest;
use App\Http\Requests\Commute\SaveCommuteRouteRequest;
use App\Http\Requests\Commute\SaveCommuteScheduleRequest;
use App\Http\Requests\Commute\StoreCommuteRequest;
use App\Http\Resources\CommuteOfferResource;
use App\Http\Responses\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CommuteController extends Controller
{
    /**
     * GET /v1/commutes — the driver's own commutes.
     */
    public function index(ListCommutesRequest $request): JsonResponse
    {
        $profile = DriverProfile::query()->whereKey($request->user()->id)->first();

        if ($profile === null) {
            return ApiResponse::success(CommuteOfferResource::collection(collect()));
        }

        $offers = $profile
            ->commuteOffers()
            ->when($request->statuses() !== [], fn ($query) => $query->whereIn('status', $request->statuses()))
            ->where(fn ($query) => $query
                ->whereNot('status', CommuteOfferStatus::Archived->value)
                ->orWhereNotNull('published_at'))
            ->with(['locations', 'schedule', 'weekdaySchedules', 'rules', 'returnCommute.weekdaySchedules', 'returnCommute.schedule', 'goingCommute.weekdaySchedules', 'goingCommute.schedule'])
            // The id is a tiebreak, not decoration: `created_at` has
            // second precision, so two commutes made in the same second have no
            // defined order without it — and an unstable sort is what makes a
            // paginated list repeat or skip rows between pages.
            ->latest('created_at')
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(CommuteOfferResource::collection($offers));
    }

    /**
     * GET /v1/commutes/{commute}.
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request, string $commute): JsonResponse
    {
        return ApiResponse::success(new CommuteOfferResource(
            $this->owned($request, $commute)->load(['locations', 'schedule', 'weekdaySchedules', 'rules', 'scheduledTrips'])
        ));
    }

    public function options(Request $request): JsonResponse
    {
        $startDate = CommuteDefaults::startDate();

        return ApiResponse::success([
            'maxPickupStops' => RouteSettings::maxPickupStops(),
            'maxDropoffStops' => RouteSettings::maxDropoffStops(),
            'maxDetourMinutes' => RouteSettings::maxTripDetourMinutes(),
            'matchRadiusMeters' => RouteSettings::matchRadiusMeters(),
            'detourTiers' => RouteSettings::detourTiers(),
            'maxScheduleMonths' => CommuteDefaults::maxScheduleMonths(),
            'returnWindowMinutes' => RouteSettings::returnWindowMinutes(),
            'commuteGapMinutes' => RouteSettings::commuteGapMinutes(),
            'preferences' => [
                CommuteRuleKey::NonSmoking->value,
                CommuteRuleKey::Quiet->value,
                CommuteRuleKey::Ac->value,
                CommuteRuleKey::NoFood->value,
                CommuteRuleKey::Music->value,
            ],
            'canMarkWomenOnly' => CommuteGuards::mayMarkWomenOnly($request->user()),
            'defaults' => [
                'commuteType' => CommuteType::Recurring->value,
                'audience' => CommuteAudience::AnyVerified->value,
                'allowsCustomPickup' => true,
                'startDate' => $startDate,
                'endDate' => CommuteDefaults::endDate(CarbonImmutable::parse($startDate)),
            ],
        ]);
    }

    /**
     * POST /v1/commutes — opens a draft (Chapter 4 steps 1, 2, 5, 6, 7).
     *
     * The route and schedule arrive through their own endpoints, because each is
     * a whole thing that has to be validated together.
     */
    #[ApiErrors(
        ErrorCode::CommuteWomenOnlyNotAllowed,
        ErrorCode::DriverNotEligible,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::NotFound,
    )]
    public function store(StoreCommuteRequest $request, CreateCommuteOfferAction $action): JsonResponse
    {
        $offer = $action->execute($this->draftingProfile($request), $request->validated());

        return ApiResponse::success(
            new CommuteOfferResource($offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])),
            status: 201,
        );
    }

    /**
     * PATCH /v1/commutes/{commute} — revises the terms (Chapter 4 §5, §6, §7).
     */
    #[ApiErrors(
        ErrorCode::DriverNotEligible,
        ErrorCode::CommuteNotEditable,
        ErrorCode::VerificationRequired,
        ErrorCode::CommuteSeatsConflict,
        ErrorCode::CommuteVehicleUnavailable,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::VehicleSeatsNotApproved,
        ErrorCode::NotFound,
    )]
    public function update(ReviseCommuteRequest $request, string $commute, ReviseCommuteOfferAction $action): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $this->assertDraftNotFrozen($offer);
        $this->assertVerifiedUnlessDraft($request, $offer);

        $offer = $action->execute($offer, $request->validated());

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])
        ));
    }

    /**
     * PUT /v1/commutes/{commute}/route — Chapter 4 §3.
     *
     * A PUT because the route is replaced as a whole.
     */
    #[ApiErrors(
        ErrorCode::DriverNotEligible,
        ErrorCode::CommuteNotEditable,
        ErrorCode::CommuteRouteInvalid,
        ErrorCode::NotFound,
    )]
    public function saveRoute(SaveCommuteRouteRequest $request, string $commute, SaveCommuteRouteAction $action): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $this->assertDraftNotFrozen($offer);

        $offer = $action->execute($offer, $request->validated());

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])
        ));
    }

    /**
     * PUT /v1/commutes/{commute}/schedule — Chapter 4 §4.
     */
    #[ApiErrors(
        ErrorCode::DriverNotEligible,
        ErrorCode::CommuteNotEditable,
        ErrorCode::CommuteIncomplete,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::ValidationFailed,
        ErrorCode::CommuteArrivalRequired,
        ErrorCode::CommuteScheduleOverlap,
        ErrorCode::NotFound,
    )]
    public function saveSchedule(SaveCommuteScheduleRequest $request, string $commute, SaveCommuteScheduleAction $action): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $this->assertDraftNotFrozen($offer);

        $offer = $action->execute($offer, $request->validated());

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])
        ));
    }

    #[ApiErrors(
        ErrorCode::CommuteNotEditable,
        ErrorCode::CommuteSeatsConflict,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::NotFound,
    )]
    public function changeSeats(ChangeCommuteSeatsRequest $request, string $commute, ChangeCommuteSeatsAction $action): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $tripIds = $action->execute(
            $offer,
            (int) $request->validated('seatsTotal'),
            (string) $request->validated('scope'),
            $request->validated('scheduledTripId'),
        );

        $ids = [];

        foreach ($tripIds as $id) {
            $ids[] = (string) $id;
        }

        return ApiResponse::success([
            'seatsTotal' => (int) $request->validated('seatsTotal'),
            'scope' => (string) $request->validated('scope'),
            'updatedDays' => count($ids),
            'tripIds' => $ids,
        ]);
    }

    #[ApiErrors(ErrorCode::CommuteIncomplete, ErrorCode::CommuteRouteUnavailable, ErrorCode::NotFound)]
    public function routePreview(Request $request, string $commute, GeoQueryEngine $geo): JsonResponse
    {
        $offer = $this->owned($request, $commute)->load('locations');

        if ($offer->route_polyline !== null) {
            return ApiResponse::success([
                'polyline' => $offer->drawableRoutePolyline(),
                'distanceMeters' => (int) $offer->route_distance_meters,
                'durationSeconds' => (int) $offer->route_duration_seconds,
            ]);
        }

        $route = $this->measureRoute($offer, $geo);

        if ($route->isFallback) {
            throw DomainException::of(ErrorCode::CommuteRouteUnavailable);
        }

        return ApiResponse::success([
            'polyline' => DrawableRoad::of($route),
            'distanceMeters' => (int) $route->distance->metres,
            'durationSeconds' => (int) $route->durationSeconds,
        ]);
    }

    /**
     * POST /v1/commutes/{commute}/publish — computes the route, writes the search
     * box, and generates the first bookable days.
     */
    #[ApiErrors(
        ErrorCode::CommuteIncomplete,
        ErrorCode::CommuteScheduleOverlap,
        ErrorCode::CommuteAcNotAvailable,
        ErrorCode::CommuteWomenOnlyNotAllowed,
        ErrorCode::CommuteInvalidTransition,
        ErrorCode::CommuteVehicleUnavailable,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::VehicleSeatsNotApproved,
        ErrorCode::DriverNotEligible,
        ErrorCode::DriverCommissionOverdue,
        ErrorCode::LicenceExpired,
        ErrorCode::NotFound,
    )]
    public function publish(Request $request, string $commute, PublishCommuteOfferAction $action): JsonResponse
    {
        $offer = $action->execute($this->notPausedByStaff($this->owned($request, $commute)));

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules', 'scheduledTrips'])
        ));
    }

    /**
     * POST /v1/commutes/{commute}/pause — stops it being found, stops new days being generated,
     * and **cancels every future confirmed booking on it**.
     *
     * 🔴 The cancellation is new, and it is the part a client has to handle. Feature 03 v5: *"It
     * cancels ALL future confirmed bookings, not active trip; displaced passengers are notified and
     * automatically added to preserved waiting list."* A run that has already begun is untouched —
     * that is Cancel Active Trip, a different decision with its own fees.
     *
     * Resuming does NOT give the seats back. She offers them to the waiting members she chooses,
     * through `POST /v1/driver/commutes/{commute}/waitlist/offers`.
     */
    #[ApiErrors(ErrorCode::CommuteInvalidTransition, ErrorCode::CommuteTripInProgress, ErrorCode::NotFound)]
    public function pause(Request $request, string $commute, ChangeCommuteStatusAction $action): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $this->assertNoLiveTrip($offer);

        $offer = $action->pause($offer);

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])
        ));
    }

    /**
     * POST /v1/commutes/{commute}/resume — catches up on the days missed while
     * paused. Refused if the vehicle or licence is no longer usable.
     */
    #[ApiErrors(
        ErrorCode::CommuteWomenOnlyNotAllowed,
        ErrorCode::CommuteInvalidTransition,
        ErrorCode::CommuteVehicleUnavailable,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::VehicleSeatsNotApproved,
        ErrorCode::CommuteScheduleOverlap,
        ErrorCode::DriverNotEligible,
        ErrorCode::DriverCommissionOverdue,
        ErrorCode::LicenceExpired,
        ErrorCode::NotFound,
    )]
    public function resume(Request $request, string $commute, ChangeCommuteStatusAction $action): JsonResponse
    {
        $offer = $action->resume($this->notPausedByStaff($this->owned($request, $commute)));

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])
        ));
    }

    /**
     * POST /v1/commutes/{commute}/duplicate — the same journey again (Feature 03 v5 §4, §5).
     *
     * 🔴 **It copies configuration and nobody else.** No booking, no seat request, no waiting list,
     * no group, no generated day — the answer is a **draft** with the route, the terms, the
     * preferences and the weekly pattern, and nothing in it that belongs to a passenger. Say so on
     * the screen: v5 asks us to "explain neither shortcut copies passengers/bookings/waiting list",
     * and a driver who assumes otherwise will publish believing her riders came with her.
     *
     * ⚠️ The date window moves: the start becomes **tomorrow** if the original's has passed, because
     * a schedule may not start in the past and a literal copy would be a draft she could not
     * publish. A window with nothing left in it carries no schedule at all — check `schedule` on
     * the response and send her to the schedule step when it is null.
     *
     * ⚠️ v5 proposes this at `/driver/commutes/{id}/duplicate`. Every other commute-management
     * endpoint in this API lives under `/commutes`, so this does too.
     */
    #[ApiErrors(
        ErrorCode::DriverNotEligible,
        ErrorCode::LicenceExpired,
        ErrorCode::CommuteVehicleUnavailable,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::VehicleSeatsNotApproved,
        ErrorCode::ValidationFailed,
        ErrorCode::NotFound,
    )]
    public function duplicate(Request $request, string $commute, DuplicateCommuteOfferAction $action): JsonResponse
    {
        $draft = $action->copy(
            $this->profile($request),
            $this->owned($request, $commute)->load(['locations', 'schedule', 'rules', 'weekdaySchedules']),
        );

        return ApiResponse::success(new CommuteOfferResource($draft), status: 201);
    }

    /**
     * POST /v1/commutes/{commute}/return — the same journey home (Feature 03 v5 §4).
     *
     * The route comes back reversed, and reversed properly: the ends swap, the advertised stops come
     * back in the opposite order, and each one's role flips. A stop where she picks somebody up near
     * home on the way to work is where she **sets her down** on the way back, so a reversal that
     * kept the roles would advertise a journey home that collects people from their own front doors.
     *
     * 🔴 **It carries no schedule, deliberately.** A journey home leaves at a different time of day,
     * and a prefilled 07:05 is a wrong value in the field a driver is least likely to re-read
     * because it already looks filled in. v5: "Reverse route prefill **only**".
     *
     * Same promise as `duplicate` about people: nothing but configuration crosses over.
     */
    #[ApiErrors(
        ErrorCode::DriverNotEligible,
        ErrorCode::LicenceExpired,
        ErrorCode::CommuteVehicleUnavailable,
        ErrorCode::CommuteSeatsExceedApproved,
        ErrorCode::VehicleSeatsNotApproved,
        ErrorCode::ValidationFailed,
        ErrorCode::CommuteNotGoing,
        ErrorCode::CommuteReturnExists,
        ErrorCode::NotFound,
    )]
    public function returnTrip(Request $request, string $commute, DuplicateCommuteOfferAction $action): JsonResponse
    {
        $draft = $action->reverse(
            $this->profile($request),
            $this->owned($request, $commute)->load(['locations', 'schedule', 'rules', 'weekdaySchedules']),
        );

        return ApiResponse::success(new CommuteOfferResource($draft), status: 201);
    }

    /**
     * DELETE /v1/commutes/{commute} — archives it. Nothing is deleted: the
     * history stays.
     *
     * Every upcoming day is cancelled, booked ones included (Feature 03 C-8). Each
     * passenger who loses a seat is told once (`commute_deleted_seat_cancelled`), and
     * every open request or waiting-list place on it closes as `COMMUTE_ARCHIVED`.
     * Refused with `COMMUTE_TRIP_IN_PROGRESS` while one of its runs is live (COM-24, COM-35): the
     * driver ends that run with Cancel Active Trip first.
     */
    #[ApiErrors(ErrorCode::CommuteInvalidTransition, ErrorCode::CommuteTripInProgress, ErrorCode::VerificationRequired, ErrorCode::NotFound)]
    public function destroy(Request $request, string $commute, ChangeCommuteStatusAction $action): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $this->assertVerifiedUnlessDraft($request, $offer);
        $this->assertNoLiveTrip($offer);

        $offer = $action->archive($offer);

        return ApiResponse::success(new CommuteOfferResource(
            $offer->load(['locations', 'schedule', 'weekdaySchedules', 'rules'])
        ));
    }

    /**
     * GET /v1/commutes/{commute}/price — the seat price RAFEEQ computes for this commute (P-1).
     *
     * Read-only. It replaces the old "fair suggested price" slider: the driver no longer chooses a
     * price (D-0016), so what he is shown is the price itself — the seat price passengers pay and
     * the share he keeps ("Seat EGP 110 · You keep EGP 100", P-3). The commission RATE is never
     * sent; the commission per seat is the difference and nobody needs it spelled out.
     *
     * 🔴 Quoted at TODAY's settings. A published commute's days each carry their own frozen price
     * (PAY-44), so this answers "what would a day generated now cost", and on a published commute
     * the two agree unless an admin moved a rate since the days were generated.
     *
     * The length is the published route's when there is one, and otherwise measured here through
     * the same routing call publishing makes — origin to destination, the suggested points not
     * being stops (item 51) — so the preview and the price the days get cannot disagree.
     */
    #[ApiErrors(ErrorCode::CommuteIncomplete, ErrorCode::VehicleSeatsNotApproved, ErrorCode::NotFound)]
    public function price(Request $request, string $commute, GeoQueryEngine $geo): JsonResponse
    {
        $offer = $this->owned($request, $commute)->load(['locations', 'vehicle']);

        $metres = $offer->route_distance_meters ?? $this->measureRoute($offer, $geo)->distance->metres;

        if ($offer->vehicle === null) {
            throw DomainException::of(ErrorCode::CommuteIncomplete, fields: [
                'missing' => ['vehicle'],
            ]);
        }

        if ($offer->vehicle->approved_seats === null) {
            // The price is divided by the approved seats; a car nobody has reviewed has none.
            throw DomainException::of(ErrorCode::VehicleSeatsNotApproved, fields: [
                'vehicleId' => [$offer->vehicle->getKey()],
            ]);
        }

        $quote = SeatPricing::quote((int) $metres, $offer->vehicle);

        return ApiResponse::success([
            // What a passenger pays for one seat, in piastres.
            'seatPricePiastres' => $quote->seatPricePiastres,
            // What you keep of each seat, in piastres. The difference is RAFEEQ's commission.
            'driverSharePiastres' => $quote->driverSharePiastres,
            'keepPiastres' => $quote->driverSharePiastres,
            'feePiastres' => $quote->commissionPiastres,
            'commission' => ['percent' => $quote->commissionRatePercent, 'minPiastres' => $quote->minCommissionPiastres],
            // The route length the price was computed from.
            'distanceKm' => round($quote->routeDistanceMeters / 1000, 1),
            // The car's review, which the price depends on.
            'tier' => $quote->tier->value,
            'approvedSeats' => (int) $quote->approvedSeats,
        ]);
    }

    /**
     * The draft's road length, measured the way publishing measures it.
     *
     * Saving a route clears `route_distance_meters` so a draft being edited does not spend a
     * provider call per keystroke; one call when the driver asks what a seat costs is the right
     * place to pay for it.
     */
    private function measureRoute(CommuteOffer $offer, GeoQueryEngine $geo): Route
    {
        $origin = $offer->locations->firstWhere('type', CommuteLocationType::Origin);
        $destination = $offer->locations->firstWhere('type', CommuteLocationType::Destination);

        if ($origin === null || $destination === null) {
            // The endpoint takes an id, and a commute with no route has no length to price.
            throw DomainException::of(ErrorCode::CommuteIncomplete, fields: [
                'missing' => ['route'],
            ]);
        }

        return $geo->routeBetween(
            new Coordinate((float) $origin->lat, (float) $origin->lng),
            new Coordinate((float) $destination->lat, (float) $destination->lng),
        );
    }

    private function draftingProfile(Request $request): DriverProfile
    {
        $user = $request->user();
        $profile = DriverProfile::query()->whereKey($user->id)->first();

        if ($profile !== null) {
            return $profile;
        }

        if (! $user->capabilities()->where('capability', Capability::Driver->value)->exists()) {
            throw DomainException::of(ErrorCode::DriverNotEligible, fields: [
                'driver' => ['NO_DRIVER_CAPABILITY'],
            ]);
        }

        $profile = new DriverProfile;
        $profile->user_id = $user->id;
        $profile->status = DriverProfileStatus::Draft->value;
        $profile->save();

        return $profile;
    }

    private function assertDraftNotFrozen(CommuteOffer $offer): void
    {
        if (CommuteState::isEditable($offer)) {
            CreateCommuteOfferAction::assertDriverMayDraft(DriverProfile::query()->whereKey($offer->driver_profile_id)->firstOrFail());
        }
    }

    private function assertVerifiedUnlessDraft(Request $request, CommuteOffer $offer): void
    {
        if (CommuteState::isEditable($offer)) {
            return;
        }

        $missing = VerificationCentre::missingFrom($request->user(), [VerificationType::GovernmentId]);

        if ($missing !== []) {
            throw DomainException::of(ErrorCode::VerificationRequired, fields: [
                'verification' => $missing,
            ]);
        }
    }

    private function profile(Request $request): DriverProfile
    {
        return DriverProfile::query()->whereKey($request->user()->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /**
     * Scoped to the caller's own commutes, answering 404 for anyone else's — a
     * 403 would confirm the id exists (Bible §6, IDOR).
     */
    /**
     * GET /v1/commutes/{commute}/cancel-preview?action=pause|delete|replace_vehicle — what it would
     * cost before she confirms (C-9, PAY-23). Every confirmed seat on an upcoming day is cancelled,
     * inside the 16-hour lock too, and each costs the driver-cancel fee by the notice she gives
     * now. `replace_vehicle` counts every commute of hers, because one car serves them all.
     *
     * Answers `{ affectedSeats, feePiastres, reason, perTrip[] }`: `reason` is `none`, `mid_notice`
     * (10–16h) or `short_notice` (< 10h); `perTrip[]` is each day's `tripId`, `departureAt`,
     * `seats`, `percent` and `feePiastres`. Show the amount on the second confirmation.
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function cancelPreview(CancelPreviewRequest $request, string $commute): JsonResponse
    {
        $offer = $this->owned($request, $commute);

        $offers = $request->validated('action') === 'replace_vehicle'
            ? CommuteOffer::query()
                ->where('driver_profile_id', $request->user()->id)
                ->whereNot('status', CommuteOfferStatus::Archived->value)
                ->get()
            : collect([$offer]);

        $bookings = $offers->flatMap(fn (CommuteOffer $one) => DisplaceConfirmedBookingsAction::futureConfirmedBookings($one));

        return ApiResponse::success(DriverFees::preview($bookings));
    }

    private function owned(Request $request, string $commuteId): CommuteOffer
    {
        return CommuteOffer::query()
            ->where('driver_profile_id', $request->user()->id)
            ->whereKey($commuteId)
            ->with('driverProfile')
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function assertNoLiveTrip(CommuteOffer $offer): void
    {
        $live = ScheduledTrip::query()
            ->where('commute_offer_id', $offer->id)
            ->whereIn('status', [ScheduledTripStatus::Preparing->value, ScheduledTripStatus::EnRoute->value, ScheduledTripStatus::InProgress->value])
            ->value('id');

        if ($live !== null) {
            throw DomainException::of(ErrorCode::CommuteTripInProgress, fields: ['tripId' => [(string) $live]]);
        }
    }

    /**
     * C04 · a commute staff paused is resumed by staff. The driver's Resume (and Publish, which
     * also leaves PAUSED) answers the transition refusal she already handles, with the reason.
     */
    private function notPausedByStaff(CommuteOffer $offer): CommuteOffer
    {
        if ($offer->operation === CommuteOperation::Stopped && $offer->operation_reason === CommuteOperationReason::ByStaff) {
            throw DomainException::of(ErrorCode::CommuteInvalidTransition, fields: [
                'operation' => [strtoupper(CommuteOperation::Stopped->value)],
                'operationReason' => [CommuteOperationReason::ByStaff->value],
            ]);
        }

        return $offer;
    }
}
