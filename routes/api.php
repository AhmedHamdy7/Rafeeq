<?php

use App\Http\Controllers\Api\V1\Account\AccountDeletionController;
use App\Http\Controllers\Api\V1\Account\AccountPhotoController;
use App\Http\Controllers\Api\V1\Account\AvatarController;
use App\Http\Controllers\Api\V1\Account\ComfortPreferenceController;
use App\Http\Controllers\Api\V1\Account\ConsentController;
use App\Http\Controllers\Api\V1\Account\DeviceController;
use App\Http\Controllers\Api\V1\Account\OnboardingController;
use App\Http\Controllers\Api\V1\Account\PhoneChangeController;
use App\Http\Controllers\Api\V1\Account\ProfileController;
use App\Http\Controllers\Api\V1\Account\PublicProfileController;
use App\Http\Controllers\Api\V1\Account\ReliabilityController;
use App\Http\Controllers\Api\V1\Account\RideRulesController;
use App\Http\Controllers\Api\V1\Account\StatsController;
use App\Http\Controllers\Api\V1\Account\SuspensionAppealController;
use App\Http\Controllers\Api\V1\Account\UserPlaceController;
use App\Http\Controllers\Api\V1\Account\VerificationController;
use App\Http\Controllers\Api\V1\Account\WarningController;
use App\Http\Controllers\Api\V1\AppVersionController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\Booking\BookingController;
use App\Http\Controllers\Api\V1\Booking\PickupPointRequestController;
use App\Http\Controllers\Api\V1\Booking\PickupPreviewController;
use App\Http\Controllers\Api\V1\Booking\SeatMoveController;
use App\Http\Controllers\Api\V1\Booking\SeatOfferController;
use App\Http\Controllers\Api\V1\Booking\SeatRequestController;
use App\Http\Controllers\Api\V1\Booking\SwapController;
use App\Http\Controllers\Api\V1\Booking\WaitlistController;
use App\Http\Controllers\Api\V1\Commute\ChangeProposalController;
use App\Http\Controllers\Api\V1\ContentController;
use App\Http\Controllers\Api\V1\Driver\CommuteController;
use App\Http\Controllers\Api\V1\Driver\CommuteDayController;
use App\Http\Controllers\Api\V1\Driver\DriverApplicationController;
use App\Http\Controllers\Api\V1\Driver\DriverDrivesController;
use App\Http\Controllers\Api\V1\Driver\DriverEarningsController;
use App\Http\Controllers\Api\V1\Driver\DriverOnboardingSummaryController;
use App\Http\Controllers\Api\V1\Driver\DriverProfileController;
use App\Http\Controllers\Api\V1\Driver\TripsRidersNeedController;
use App\Http\Controllers\Api\V1\Driver\VehicleController;
use App\Http\Controllers\Api\V1\Group\GroupAbsenceController;
use App\Http\Controllers\Api\V1\Group\GroupController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\Notification\ChatController;
use App\Http\Controllers\Api\V1\Notification\NotificationController;
use App\Http\Controllers\Api\V1\Payment\DebtController;
use App\Http\Controllers\Api\V1\Payment\MoneyController;
use App\Http\Controllers\Api\V1\PlaceController;
use App\Http\Controllers\Api\V1\PlaceSuggestionController;
use App\Http\Controllers\Api\V1\PopularPlaceController;
use App\Http\Controllers\Api\V1\Rating\RatingController;
use App\Http\Controllers\Api\V1\RidesOverviewController;
use App\Http\Controllers\Api\V1\Safety\SafetyController;
use App\Http\Controllers\Api\V1\Search\BrowseCommutesController;
use App\Http\Controllers\Api\V1\Search\CommuteDemandController;
use App\Http\Controllers\Api\V1\Search\CommuteDetailController;
use App\Http\Controllers\Api\V1\Search\MatchOpenedController;
use App\Http\Controllers\Api\V1\Search\RecentSearchController;
use App\Http\Controllers\Api\V1\Search\SavedSearchController;
use App\Http\Controllers\Api\V1\Search\SearchController;
use App\Http\Controllers\Api\V1\Search\SearchPreviewController;
use App\Http\Controllers\Api\V1\SupportChatController;
use App\Http\Controllers\Api\V1\Testing\TestingCasesController;
use App\Http\Controllers\Api\V1\Testing\TestingController;
use App\Http\Controllers\Api\V1\Testing\TestingDataController;
use App\Http\Controllers\Api\V1\Testing\TestingDiscoveryController;
use App\Http\Controllers\Api\V1\Testing\TestingPaymentsController;
use App\Http\Controllers\Api\V1\Testing\TestingPromptsController;
use App\Http\Controllers\Api\V1\Testing\TestingRecordsController;
use App\Http\Controllers\Api\V1\Testing\TestingReturnTripsController;
use App\Http\Controllers\Api\V1\Testing\TestingRideDayController;
use App\Http\Controllers\Api\V1\Testing\TestingSafetyController;
use App\Http\Controllers\Api\V1\Testing\TestingScenarioController;
use App\Http\Controllers\Api\V1\Testing\TestingStatesController;
use App\Http\Controllers\Api\V1\Testing\TestingSuspensionController;
use App\Http\Controllers\Api\V1\Testing\TestingToolsController;
use App\Http\Controllers\Api\V1\Testing\TestingTripsController;
use App\Http\Controllers\Api\V1\Testing\TestingUndoController;
use App\Http\Controllers\Api\V1\Trip\AttendanceController;
use App\Http\Controllers\Api\V1\Trip\DriveDayController;
use App\Http\Controllers\Api\V1\Trip\DriverTripController;
use App\Http\Controllers\Api\V1\Trip\LiveActivityController;
use App\Http\Controllers\Api\V1\Trip\NavigationRouteController;
use App\Http\Controllers\Api\V1\Trip\TripController;
use App\Http\Controllers\Api\V1\Trip\TripLocationController;
use App\Http\Controllers\Api\V1\Trip\WaitTimerController;
use App\Http\Controllers\Api\V1\Undo\UndoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — /v1
|--------------------------------------------------------------------------
|
| Versioned per RAFEEQ_MASTER_PLAN.md §15.4: /v1 must never receive a
| breaking change.
|
| Three access tiers, and which one a route sits in is a security decision:
|
|   public      — no credential at all (OTP request/verify, session refresh)
|   signed-in   — a valid access token, but the account may be suspended and
|                 the profile may be half-finished. Only the routes someone
|                 in that state genuinely needs live here.
|   active      — a usable account: not suspended, profile complete. Every
|                 feature route from Phase 3 onward belongs in this group.
|
*/

Route::prefix('v1')->group(function (): void {

    Route::get('content/{key}', [ContentController::class, 'show']);

    // Public: the app asks on every launch, before sign-in. Never refused for being out of date.
    Route::get('app/version', [AppVersionController::class, 'show'])->middleware('throttle:120,1');

    Route::prefix('auth')->group(function (): void {
        Route::post('otp/request', [OtpController::class, 'request']);
        Route::post('otp/verify', [OtpController::class, 'verify']);

        // Unauthenticated: called exactly when the access token has expired.
        // The refresh token in the body is the credential.
        Route::post('session/refresh', [SessionController::class, 'refresh']);

        Route::middleware('auth:sanctum')->group(function (): void {
            // Reachable while suspended on purpose: this is how the app
            // learns it is suspended, and how the person signs out
            // (scenario H — never trap someone with no way out).
            Route::get('me', [SessionController::class, 'me']);
            Route::post('logout', [SessionController::class, 'logout']);
        });
    });

    Route::prefix('testing')->middleware(['testing.api', 'auth:sanctum'])->group(function (): void {
        Route::post('driver/approve', [TestingController::class, 'approveDriver']);
        Route::post('commutes/linked-pair', [TestingReturnTripsController::class, 'linkedPair']);
        Route::delete('account', [TestingController::class, 'destroyAccount']);
        Route::post('trips/{trip}/departure', [TestingController::class, 'moveDeparture']);
        Route::post('trips/{trip}/position', [TestingController::class, 'placeCar']);
        Route::post('driver/vehicles/{vehicle}/approve', [TestingController::class, 'approveVehicle']);
        Route::post('driver/vehicles/{vehicle}/reject', [TestingController::class, 'rejectVehicle']);
        Route::post('debt/payments/{payment}/confirm', [TestingScenarioController::class, 'confirmPayment']);
        Route::post('debt/payments/{payment}/reject', [TestingScenarioController::class, 'rejectPayment']);
        Route::post('debt/deadline', [TestingScenarioController::class, 'debtDeadline']);
        Route::post('debt/age', [TestingScenarioController::class, 'ageDebt']);
        Route::post('trips/{trip}/wait-timers/expire', [TestingScenarioController::class, 'expireWait']);
        Route::post('driver/suspend', [TestingScenarioController::class, 'suspend']);
        Route::post('driver/reinstate', [TestingScenarioController::class, 'reinstate']);
        Route::post('driver/documents/{key}/expiry', [TestingScenarioController::class, 'documentExpiry']);
        Route::post('bookings/{booking}/age', [TestingScenarioController::class, 'ageBooking']);
        Route::post('jobs/{name}/run', [TestingScenarioController::class, 'runJob']);
        Route::post('attendance', [TestingScenarioController::class, 'seedHistory']);
        Route::post('reliability/appeals/{appeal}/decide', [TestingRecordsController::class, 'decideAppeal']);
        Route::post('reliability/reset', [TestingRecordsController::class, 'resetReliability']);
        Route::post('reliability/events/{event}/age', [TestingRecordsController::class, 'ageEvent']);
        Route::post('reliability/events', [TestingRecordsController::class, 'writeEvents']);
        Route::post('ratings/reports/{report}/decide', [TestingRecordsController::class, 'decideReport']);
        Route::delete('driver/vehicles/{vehicle}', [TestingRecordsController::class, 'deleteVehicle']);
        Route::post('seat-offers/{offer}/close', [TestingTripsController::class, 'closeOffer']);
        Route::post('seat-offers/{offer}/widen-now', [TestingTripsController::class, 'widenOffer']);
        Route::post('swaps/{swap}/age', [TestingTripsController::class, 'ageSwap']);
        Route::post('undo/{token}/expire', [TestingUndoController::class, 'expire']);
        Route::post('places/build-popular', [TestingDiscoveryController::class, 'buildPopular']);
        Route::post('demand/build-trips', [TestingDiscoveryController::class, 'buildTrips']);
        Route::post('commute-demands/{demand}/expire', [TestingTripsController::class, 'expireDemand']);
        Route::post('notifications', [TestingTripsController::class, 'writeNotification']);
        Route::post('bookings/{booking}/dispute/decide', [TestingCasesController::class, 'decideDispute']);
        Route::post('incidents/{incident}/decide', [TestingCasesController::class, 'decideIncident']);
        Route::post('incidents/{incident}/age', [TestingCasesController::class, 'ageIncident']);
        Route::post('account/suspension/appeal/decide', [TestingSuspensionController::class, 'decideAppeal']);
        Route::post('account/suspension/age', [TestingSuspensionController::class, 'age']);
        Route::post('account/ban', [TestingSuspensionController::class, 'ban']);
        Route::post('bookings/{booking}/rating-prompt', [TestingPromptsController::class, 'ratingPrompt']);
        Route::get('rating-prompt', [TestingPromptsController::class, 'explainRatingPrompt']);
        Route::post('realtime/account-banned', [TestingPromptsController::class, 'accountBanned']);
        Route::get('safety/auto-share/messages', [TestingSafetyController::class, 'autoShareMessages']);
        Route::get('safety/contact-messages', [TestingSafetyController::class, 'contactMessages']);
        Route::post('faults', [TestingToolsController::class, 'addFault']);
        Route::get('faults', [TestingToolsController::class, 'listFaults']);
        Route::delete('faults', [TestingToolsController::class, 'clearFaults']);
        Route::post('payments/instapay', [TestingPaymentsController::class, 'instapay']);
        Route::post('rate-limit', [TestingToolsController::class, 'rateLimit']);
        Route::post('session/revoke', [TestingToolsController::class, 'revokeSession']);
        Route::put('content/{key}', [TestingToolsController::class, 'writeContent']);
        Route::delete('content/{key}', [TestingToolsController::class, 'removeContent']);
        Route::post('push', [TestingTripsController::class, 'push']);
        Route::get('push-log', [TestingTripsController::class, 'pushLog']);
        Route::post('reset', [TestingDataController::class, 'reset']);
        Route::post('seed/past-bookings', [TestingDataController::class, 'seedHistory']);
        Route::post('seat-requests/{seatRequest}/age', [TestingDataController::class, 'ageSeatRequest']);
        Route::post('debt/seed', [TestingDataController::class, 'seedDebt']);
        Route::post('credits', [TestingDataController::class, 'credit']);
        Route::post('bookings/{booking}/fields', [TestingDataController::class, 'bookingFields']);
        Route::post('trips/{trip}/location/age', [TestingDataController::class, 'ageLocation']);
        Route::post('change-proposals/{proposal}/deadline', [TestingStatesController::class, 'proposalDeadline']);
        Route::post('change-proposals/{proposal}/effective', [TestingStatesController::class, 'proposalEffective']);
        Route::post('pickup-requests/{pickupRequest}/expire', [TestingStatesController::class, 'expirePickupRequest']);
        Route::post('seat-requests/{seatRequest}/close', [TestingStatesController::class, 'closeSeatRequest']);
        Route::post('seat-requests/{seatRequest}/expire-now', [TestingStatesController::class, 'expireSeatRequestNow']);
        Route::post('attendance/evening-check/run', [TestingRideDayController::class, 'eveningCheck']);
        Route::post('trips/{trip}/leave-reminders/run', [TestingRideDayController::class, 'leaveReminders']);
        Route::post('clock/plate-day', [TestingRideDayController::class, 'plateDay']);
        Route::post('debt/entries/{entry}/appeal/decide', [TestingRideDayController::class, 'decideUnpaid']);
        Route::patch('account/fields', [TestingStatesController::class, 'accountFields']);
        Route::post('commutes/{commute}/pause/apply-now', [TestingTripsController::class, 'applyPauseNow']);
        Route::post('trips/{trip}/cancel-by-platform', [TestingStatesController::class, 'cancelByPlatform']);
        Route::post('driver/application/state', [TestingStatesController::class, 'applicationState']);
        Route::post('driver/blocker', [TestingStatesController::class, 'setBlocker']);
        Route::delete('driver/blocker', [TestingStatesController::class, 'clearBlocker']);
    });

    Route::prefix('testing')->middleware('testing.api')->group(function (): void {
        Route::post('otp/expire', [TestingToolsController::class, 'expireOtp']);
        Route::post('otp/unlock', [TestingToolsController::class, 'unlockOtp']);
        Route::post('faults/by-phone', [TestingToolsController::class, 'addPhoneFault']);
        Route::get('faults/by-phone', [TestingToolsController::class, 'listPhoneFaults']);
        Route::delete('faults/by-phone', [TestingToolsController::class, 'clearPhoneFaults']);
    });

    Route::prefix('account')->middleware('auth:sanctum')->group(function (): void {
        // Device management stays reachable while suspended: revoking a
        // stolen phone (scenario G) must not depend on account standing.
        Route::get('devices', [DeviceController::class, 'index']);
        Route::delete('devices/{device}/session', [DeviceController::class, 'destroySession']);
        Route::patch('devices/current/security', [DeviceController::class, 'updateSecurity']);

        /*
         * Deleting the account (F1-4, PROF-31). Outside the `active` group for the same reason as
         * the devices above: nobody may be trapped in an account, suspended or not. The debt rule
         * still holds — a suspension does not excuse what she owes.
         */
        Route::get('deletion', [AccountDeletionController::class, 'show']);
    });

    Route::delete('account', [AccountDeletionController::class, 'destroy'])->middleware('auth:sanctum');

    Route::prefix('account')->middleware('auth:sanctum')->group(function (): void {

        Route::get('consents', [ConsentController::class, 'index']);
        Route::post('consents', [ConsentController::class, 'store']);

        /*
         * The caller's own numbers, for the profile screen (ERD §23.1 gap #2 — the
         * passenger had nowhere for "12 trips · ⭐ 4.9 · 96% on-time" to come from).
         *
         * 🔒 Own stats only, and there is no route that returns anybody else's as a
         * block: what one member may know about another is the narrower summary embedded
         * in a match card or a member list, where there is a reason to see it.
         */
        Route::get('stats', [StatsController::class, 'show'])->middleware('etag.aggregate:account_stats');
        Route::get('record', [StatsController::class, 'record'])->middleware('etag.aggregate:account_record');
        Route::get('photo', [AccountPhotoController::class, 'show']);
        Route::post('photo', [AccountPhotoController::class, 'store'])->middleware('account.active');
        Route::delete('photo', [AccountPhotoController::class, 'destroy']);
        Route::post('phone/change', [PhoneChangeController::class, 'start'])->middleware('account.active');
        Route::post('phone/verify', [PhoneChangeController::class, 'verify'])->middleware('account.active');

        /*
         * Her reliability standing, and every event behind it (Feature 03 v5).
         *
         * 🔴 v5 builds enforcement on this number — a monthly admin review, a temporary
         * suspension, a permanent ban — so somebody whose account can end on it has to be able to
         * read it, and the reasons, before the review rather than after. The score never travels
         * without the line items.
         *
         * 🔒 Only ever about the caller. There is no parameter for whose reliability to read at any
         * access level: it is a judgement, and a judgement about somebody else is not something a
         * member may look up.
         */
        Route::get('reliability', [ReliabilityController::class, 'show']);

        /*
         * 🔴 Her appeal against one event (Feature 03 v5 §115: a ban comes "with appeal").
         *
         * This was the missing half of a mechanism that already had its outcome: the ledger could
         * record a reversal from the day it was built and nothing could ever write one, because
         * there was no way to file. Filing changes nothing by itself — a reviewer decides, and she
         * is told either way — but a score that can end an account has to be answerable.
         */
        Route::post('reliability/events/{event}/appeal', [ReliabilityController::class, 'appeal'])
            ->middleware('throttle:safety-reports');

        Route::post('reliability/events/{event}/evidence', [ReliabilityController::class, 'attachEvidence'])
            ->middleware('throttle:safety-reports');

        Route::post('reliability/groups/{groupId}/appeal', [ReliabilityController::class, 'appealGroup'])
            ->middleware('throttle:safety-reports');

        Route::post('reliability/groups/{groupId}/evidence', [ReliabilityController::class, 'attachGroupEvidence'])
            ->middleware('throttle:safety-reports');

        /*
         * The escalating warnings, and her answer to one (Feature 03 v5 §239).
         *
         * 🔴 A different mechanism from the reliability score above, which v5 describes separately
         * and this codebase keeps separate: the score is the aggregate a monthly review reads, and
         * these are the sentences she is actually TOLD — "1st warning", then a fee becomes
         * possible. One without the other is either a fee nobody saw coming or a warning with no
         * cumulative meaning.
         *
         * 🔒 Hers only, no parameter for whose to read, and the dispute is the "dispute link" v5
         * requires beside every displayed warning — a warning recorded about somebody by somebody
         * else, which escalates to money, has to be answerable.
         */
        /*
         * 🔴 The Appeal button on the suspension banner (AUTH-19, follow-up F1-3). Outside
         * `account.active` on purpose: the only person who can use it is a suspended one.
         */
        Route::post('suspension/appeal', [SuspensionAppealController::class, 'store'])
            ->middleware('throttle:safety-reports');

        Route::get('warnings', [WarningController::class, 'index']);
        Route::post('warnings/{warning}/dispute', [WarningController::class, 'dispute'])
            ->middleware('throttle:safety-reports');

        // The Verification Centre stays reachable while suspended: scenario H
        // allows an appeal, and seeing what was checked is part of that.
        Route::get('verifications', [VerificationController::class, 'index']);

        // Reached by a short-lived signed URL. `signed` bounds the lifetime,
        // `auth:sanctum` and the ownership check inside bound who it works for
        // — a signature alone only proves we issued the link.
        Route::get('verifications/documents/{document}', [VerificationController::class, 'showDocument'])
            ->middleware('signed')
            ->name('verification.documents.show');

        // Submitting new evidence is an account action, so it needs a usable
        // account: profile complete (the reviewer compares the name on the
        // document against it) and not suspended.
        Route::middleware(['account.active', 'profile.complete'])->group(function (): void {
            Route::post('verifications/organization', [VerificationController::class, 'verifyOrganization']);
            Route::post('verifications/{type}/documents', [VerificationController::class, 'storeDocument']);
            Route::post('verifications/{type}/submit', [VerificationController::class, 'submit']);
        });

        /*
         * Where an interrupted sign-up resumes (Feature 01 v3 §5).
         *
         * 🔴 Behind `auth:sanctum` and NOTHING else, which is the whole point. Its job is to
         * answer "how far did this account get", so gating it on a complete profile would make it
         * unavailable in exactly the state it exists to describe. It stays reachable while
         * suspended too — it is the call that returns `RESTRICTED_ACCOUNT`, and a client that
         * could not ask would have no way to learn why it is stuck.
         */
        Route::get('onboarding-state', [OnboardingController::class, 'state']);

        /*
         * Preferences likewise: the intro slides are seen BEFORE the profile exists, so recording
         * that they were seen cannot require one. Nothing here grants anything, so there is no
         * reason to hold it behind account standing either.
         */
        Route::patch('preferences', [OnboardingController::class, 'updatePreferences']);

        /*
         * What the inside of the car should be like, per mode (Feature 02 v3).
         *
         * 🔒 Stored and returned, and nothing else — nothing in search or matching reads these.
         * v3: "Avoid claiming these are strict filters until matching rules are defined."
         */
        Route::get('ride-rules', [RideRulesController::class, 'show']);
        Route::put('ride-rules', [RideRulesController::class, 'update']);
        Route::get('comfort-preferences', [ComfortPreferenceController::class, 'index']);
        Route::patch('comfort-preferences', [ComfortPreferenceController::class, 'update']);

        // Completing the profile is blocked while suspended — it is a
        // profile-sensitive action, which scenario H lists explicitly.
        Route::middleware('account.active')->group(function (): void {
            Route::put('profile/basic', [ProfileController::class, 'storeBasic']);

            /*
             * The role step comes immediately after the profile, so a complete profile is
             * required: it enforces the documented order rather than trusting the app to follow
             * it, and F01 §5 is explicit that somebody who skipped ahead is sent back to the
             * profile first.
             */
            Route::post('initial-role', [OnboardingController::class, 'storeInitialRole'])
                ->middleware('profile.complete');

            /*
             * "Become a driver" later, on the same account (F1-7, F2-10; decision E6). Same gate as
             * the role step it extends; idempotent, and no OTP — the person is already signed in.
             */
            Route::post('capabilities/driver', [OnboardingController::class, 'addDriverCapability'])
                ->middleware('profile.complete');
        });
    });

    /*
     * Becoming and being a driver (Chapter 3).
     *
     * `verified:government_id` is the first real consumer of the gate built in
     * Phase 3: Rafeeq does not let an unverified identity apply to carry
     * passengers. Its refusal names the missing level, so the app can save the
     * intent, send the person to verify, and bring them back here.
     */
    Route::prefix('driver')
        ->middleware(['auth:sanctum', 'account.active', 'profile.complete'])
        ->group(function (): void {
            // Outside the verification gate on purpose: this endpoint exists to
            // TELL someone what they are missing, so gating it would leave them
            // with a refusal and no explanation.
            Route::get('eligibility', [DriverApplicationController::class, 'eligibility']);

            /*
             * The five-item checklist (Feature 02 v3). Outside the gate for the same reason as
             * `eligibility`: it is the screen that explains what is missing, so requiring the
             * thing it explains would make it unreachable in the one state it exists for.
             */
            Route::get('verification', [DriverApplicationController::class, 'verification']);

            /*
             * 🔴 No `verified:government_id` here any more (F2-1, PROF-13, E1): the five driver
             * items go in ANY order, as drafts, before a reviewer has looked at anything. Licence,
             * application and car used to wait for an approved ID, so a driver uploaded one thing,
             * waited a day, and came back for the rest. Nothing here grants anything: submit needs
             * all five uploaded, and approval needs the ID and the selfie APPROVED (F2-2). Publishing
             * keeps its own `verified:government_id` gate below.
             */
            Route::get('application', [DriverApplicationController::class, 'show']);
            Route::post('application', [DriverApplicationController::class, 'store']);
            Route::put('application/licence', [DriverApplicationController::class, 'updateLicence']);
            Route::post('application/submit', [DriverApplicationController::class, 'submit']);
            Route::delete('application', [DriverApplicationController::class, 'withdraw']);

            Route::get('vehicles', [VehicleController::class, 'index']);
            Route::get('vehicles/{vehicle}', [VehicleController::class, 'show']);
            Route::post('vehicles', [VehicleController::class, 'store']);
            Route::patch('vehicles/{vehicle}', [VehicleController::class, 'update']);
            Route::get('vehicles/{vehicle}/seat-plan', [VehicleController::class, 'seatPlan']);
            Route::post('vehicles/{vehicle}/activate', [VehicleController::class, 'activate']);
            Route::post('vehicles/{vehicle}/documents', [VehicleController::class, 'storeDocument']);
        });

    Route::prefix('commutes')
        ->middleware(['auth:sanctum', 'account.active', 'profile.complete'])
        ->group(function (): void {
            Route::get('/', [CommuteController::class, 'index']);
            Route::post('/', [CommuteController::class, 'store']);
            Route::get('options', [CommuteController::class, 'options']);
            Route::get('{commute}', [CommuteController::class, 'show']);
            Route::patch('{commute}', [CommuteController::class, 'update']);
            Route::delete('{commute}', [CommuteController::class, 'destroy']);

            // PUT, not PATCH: each is replaced as a whole, because half a route
            // or half a schedule can describe a journey that makes no sense.
            Route::put('{commute}/route', [CommuteController::class, 'saveRoute']);
            Route::put('{commute}/schedule', [CommuteController::class, 'saveSchedule']);

            Route::post('{commute}/publish', [CommuteController::class, 'publish']);

            Route::get('{commute}/route-preview', [CommuteController::class, 'routePreview']);

            /*
             * The seat price RAFEEQ computes (P-1, PAY-42), read-only. It replaced the old
             * `price-suggestion` slider when the driver stopped choosing the price (D-0016).
             */
            Route::get('{commute}/price', [CommuteController::class, 'price']);
            Route::get('{commute}/road-demand', [CommuteController::class, 'roadDemand']);
            Route::get('{commute}/road-pickups', [CommuteController::class, 'roadPickups']);
        });

    /*
     * Publishing and running commutes (Chapter 4).
     *
     * An unverified identity does not carry passengers. Eligibility to publish is re-checked inside
     * the Actions too, because a draft can sit for weeks while a licence lapses or a vehicle is
     * suspended.
     */
    Route::prefix('commutes')
        ->middleware(['auth:sanctum', 'account.active', 'profile.complete', 'verified:government_id'])
        ->group(function (): void {
            Route::get('{commute}/upcoming-days', [CommuteDayController::class, 'upcoming']);
            Route::get('{commute}/days/{date}/cancel-preview', [CommuteDayController::class, 'cancelPreview']);
            Route::post('{commute}/days/{date}/cancel', [CommuteDayController::class, 'cancel']);
            Route::get('{commute}/pause-preview', [CommuteController::class, 'pausePreview']);
            Route::get('{commute}/delete-preview', [CommuteController::class, 'deletePreview']);

            Route::post('{commute}/pause', [CommuteController::class, 'pause']);
            Route::post('{commute}/resume', [CommuteController::class, 'resume']);

            /*
             * The two create shortcuts (Feature 03 v5 §4, §5).
             *
             * 🔴 Both answer with a DRAFT carrying configuration and nobody else — v5: "explain
             * neither shortcut copies passengers/bookings/waiting list". The danger is that every
             * booking, seat request and waiting-list row hangs off the commute being copied, so a
             * shortcut written as "copy the commute and its relations" would carry real passengers
             * into a journey they never agreed to.
             *
             * ⚠️ v5 proposes these under `/driver/commutes/{id}`. Every other commute-management
             * endpoint here lives under `/commutes`, and one resource should not answer on two
             * prefixes.
             */
            Route::post('{commute}/duplicate', [CommuteController::class, 'duplicate']);
            Route::patch('{commute}/auto-book', [CommuteController::class, 'autoBook']);
        });

    /*
     * The shared place catalogue. Only needs a signed-in account: a passenger
     * searching for a meeting point has no reason to be verified first, and
     * gating it would make the map unusable before verification.
     */
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('places', [PlaceController::class, 'index']);
        Route::get('places/suggestions', [PlaceSuggestionController::class, 'index']);
        Route::get('places/popular', [PopularPlaceController::class, 'index']);

        /*
         * The two screens the app opens on.
         *
         * Signed in and nothing more, deliberately — these are the screens that TELL a
         * person what is still missing (the verification banner on one, "publish a
         * route" on the other). Gating them behind a complete profile or a verified
         * identity would hide the instructions behind the requirement they explain.
         *
         * `driver/home` is outside the driver group below for the same reason: it is
         * reachable by anyone, because the role switch lives on it and a passenger who
         * taps "drive" needs an answer rather than a 403.
         */
        Route::get('home', [HomeController::class, 'passenger'])->middleware(['account.active', 'etag.aggregate:home']);
        Route::get('rides/overview', RidesOverviewController::class)->middleware(['account.active', 'etag.aggregate:rides_overview']);
        Route::get('driver/home', [HomeController::class, 'driver'])->middleware(['account.active', 'etag.aggregate:driver_home']);
        Route::get('driver/profile', [DriverProfileController::class, 'show'])->middleware(['account.active', 'etag.aggregate:driver_profile']);
        Route::get('driver/onboarding-summary', DriverOnboardingSummaryController::class)->middleware('account.active');
        Route::post('undo/{token}', UndoController::class);

        /*
         * The Safety Centre (Chapter 10).
         *
         * 🔴 In the SIGNED-IN tier on purpose, alongside "see that I am suspended" and "revoke a
         * stolen phone" — not behind `account.active`, not behind a verification gate. Somebody in
         * trouble at a roadside will not finish uploading a national ID first, and a 403 at that
         * moment is the worst answer this platform could give. The only thing that may fail on the
         * SOS path is the database.
         *
         * 🔒 Every route is scoped to the caller. Nothing here reads another person's contacts,
         * reports, or blocks — and the blocked list is one-directional: who I blocked, never who
         * blocked me, because the second would tell somebody they have been blocked.
         */
        Route::post('sos', [SafetyController::class, 'triggerSos']);
        Route::post('sos/{sos}/cancel', [SafetyController::class, 'cancelSos']);

        Route::get('safety/emergency-contacts', [SafetyController::class, 'contacts']);
        Route::post('safety/emergency-contacts', [SafetyController::class, 'addContact']);
        Route::patch('safety/emergency-contacts/{contact}', [SafetyController::class, 'updateContact']);
        Route::delete('safety/emergency-contacts/{contact}', [SafetyController::class, 'removeContact']);
        Route::put('safety/auto-share', [SafetyController::class, 'setAutoShare']);

        /*
         * "Share Live Trip" — a temporary tokenised link a trusted contact opens.
         *
         * 🔒 The public page itself is NOT here: it is `GET /s/{token}` in routes/web.php, because
         * it is a page for a person and the token is its whole credential. These three are the
         * authenticated side — make a link, see whether anybody opened it, stop it.
         */
        Route::post('trips/{trip}/live-share', [SafetyController::class, 'shareLiveTrip']);
        Route::get('safety/live-shares', [SafetyController::class, 'liveShares']);
        Route::delete('safety/live-shares/{share}', [SafetyController::class, 'revokeLiveShare']);

        Route::get('safety/blocked-users', [SafetyController::class, 'blocked']);
        // What a block would cancel and cost, shown before the confirm (Feature 03 files X-4).
        Route::get('safety/blocked-users/preview', [SafetyController::class, 'blockPreview']);
        Route::post('safety/blocked-users', [SafetyController::class, 'block']);
        Route::delete('safety/blocked-users/{user}', [SafetyController::class, 'unblock']);

        /*
         * Ratings (Chapter 9, screen 37).
         *
         * 🔴 Double-blind, and enforced in the data rather than in the screen (pitfall #26). Every
         * route here is about the caller's OWN rating — the one thing they may read before the
         * reveal. There is deliberately no route that returns somebody else's: that needs the
         * `visible()` filter, and mixing the two in one controller is how the filter gets
         * forgotten on the convenient path.
         *
         * In the signed-in tier rather than behind `account.active`: a suspended account still has
         * journeys it travelled on, and the other person is owed the rating as much as before.
         */
        // Content staff write on the dashboard (help, support contact, terms, guidelines).
        Route::get('support/contact', [ContentController::class, 'supportContact']);

        /*
         * Support chat: the member writes, staff answer from the dashboard. Signed-in tier, not
         * active: a suspended or banned member is exactly who most needs to reach support.
         */
        Route::get('support/chat', [SupportChatController::class, 'show']);
        Route::post('support/chat/messages', [SupportChatController::class, 'send'])->middleware('throttle:30,1');
        Route::post('support/chat/read', [SupportChatController::class, 'read']);

        /*
         * Notifications (Phase 12, Chapter 11). Signed-in tier, not active: a member whose
         * account was just put on hold must still be able to read the notice saying so.
         */
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::patch('notifications/read', [NotificationController::class, 'markRead']);
        Route::delete('notifications', [NotificationController::class, 'destroy']);
        Route::get('notifications/preferences', [NotificationController::class, 'preferences']);
        Route::patch('notifications/preferences', [NotificationController::class, 'updatePreferences']);

        Route::get('ratings/pending', [RatingController::class, 'pending']);
        Route::get('ratings/mine', [RatingController::class, 'mine']);
        Route::post('bookings/{booking}/rating', [RatingController::class, 'store']);
        Route::post('bookings/{booking}/rating-prompt/dismiss', [RatingController::class, 'dismissPrompt']);
        Route::patch('ratings/{rating}', [RatingController::class, 'update']);

        /*
         * Reviews, as a stranger sees them — and as their subject does.
         *
         * 🔒 Keyed on the COMMUTE rather than on a user id, because no payload in this API returns
         * a user identifier and a `/users/{id}/reviews` route would have forced us to start. The
         * client already holds the commute id from search.
         */
        Route::get('commutes/{commute}/reviews', [RatingController::class, 'commuteReviews']);
        Route::get('ratings/about-me', [RatingController::class, 'aboutMe']);
        Route::get('ratings/tags', [RatingController::class, 'tags']);
        Route::post('ratings/{rating}/report', [RatingController::class, 'report']);

        /*
         * Reports. Rate-limited per Chapter 10 §Security, generously: the failure to avoid is
         * refusing a real report, not admitting a spurious one that a human reads and closes.
         */
        Route::get('incidents', [SafetyController::class, 'incidents']);
        Route::get('incidents/{incident}', [SafetyController::class, 'showIncident']);
        Route::post('incidents', [SafetyController::class, 'reportIncident'])
            ->middleware('throttle:safety-reports');
        // HISTORY-10: appeal the decision on your own report. Same limiter as filing one.
        Route::post('incidents/{incident}/appeal', [SafetyController::class, 'appealIncident'])
            ->middleware('throttle:safety-reports');

        /*
         * Evidence on a report.
         *
         * 🔒 Metadata out, bytes in. There is no route at any access level on this API that returns
         * a file, a URL or a stored path — the reviewer reads evidence through the dashboard, which
         * authenticates against a separate user table. Pitfall #23.
         *
         * The upload shares the reports' rate limiter rather than running unthrottled: an
         * authenticated image-processing endpoint is the most expensive thing a signed-in account
         * can reach, and the cap per report bounds storage but not the work of being refused.
         */
        Route::get('incidents/{incident}/evidence', [SafetyController::class, 'evidence']);
        Route::post('incidents/{incident}/evidence', [SafetyController::class, 'attachEvidence'])
            ->middleware('throttle:safety-reports');
    });

    /*
     * Finding a commute (Chapter 5).
     *
     * A complete profile is required and verification is not: searching is how
     * someone decides whether Rafeeq is worth verifying for, and gating it would
     * make the product unevaluable. What a passenger is ELIGIBLE to see is decided
     * inside the query from their own account — a women-only commute excludes
     * non-women there, before anything is scored.
     *
     * 🔒 Every demand route is scoped to the authenticated owner. There is no
     * endpoint, at any access level, that returns one passenger's saved request to
     * anybody else — drivers included.
     */
    Route::middleware(['auth:sanctum', 'account.active', 'profile.complete'])->group(function (): void {
        /*
         * A member's profile as a stranger sees it (Feature 02 v3).
         *
         * 🔒 Here rather than in the public tier despite being called a "public profile": it is the
         * one payload reachable for an ARBITRARY user id, so left unauthenticated it is a scraper's
         * index of the platform's drivers. Deliberately NOT behind the verified tier either — a
         * passenger needs no verification to check out the driver she is about to ride with, and
         * that is the thing we most want her to do.
         */
        Route::get('users/{user}/public-profile', [PublicProfileController::class, 'show']);

        // The image behind `avatarPath`. Inline-renderable because it is re-encoded on approval
        // rather than being the uploaded document — see the controller.
        Route::get('users/{user}/avatar', [AvatarController::class, 'show']);

        Route::get('search/commutes', [SearchController::class, 'commutes']);
        Route::get('search/commutes/preview', SearchPreviewController::class);
        Route::get('search/commutes/browse', BrowseCommutesController::class);

        /*
         * A commute as a passenger reads it (DISCOVER-1). Not `GET /commutes/{commute}`, which is
         * the driver's own and verified-only: a passenger is never verified to search or request
         * (D-0012). Same eligibility as the search; the whole route line and its real ends.
         */
        Route::get('commutes/{commute}/public', [CommuteDetailController::class, 'show']);

        Route::get('commute-demands', [CommuteDemandController::class, 'index']);
        Route::get('commute-demands/{demand}', [CommuteDemandController::class, 'show']);
        // Edit it, or pause / resume it (S-4, BOOK-06).
        Route::patch('commute-demands/{demand}', [CommuteDemandController::class, 'update']);
        Route::post('commute-demands', [CommuteDemandController::class, 'store']);
        Route::delete('commute-demands/{demand}', [CommuteDemandController::class, 'destroy']);

        Route::get('matches', [CommuteDemandController::class, 'matches']);
        // She tapped one: what turns "N new commutes match your demand" on Home into a count of
        // matches she has not seen, rather than of every match there ever was (HOME-8).
        Route::post('matches/{match}/opened', MatchOpenedController::class);

        Route::get('saved-searches', [SavedSearchController::class, 'index']);
        Route::post('saved-searches', [SavedSearchController::class, 'store']);
        Route::delete('saved-searches/{search}', [SavedSearchController::class, 'destroy']);

        /*
         * The chips under the search box (Feature 03 v5 §3).
         *
         * 🔴 Three tables and three different promises, which v5 is emphatic about keeping apart:
         * "Clear All removes history, **not demands**", and "search alone doesn't create a demand".
         * A recent search is a convenience nobody asked for, a saved search is one she named, and a
         * demand is a standing instruction that makes the platform notify her. The DELETE here
         * touches only the first.
         *
         * 🔒 No user id and no filter on any of them: a recent search is where somebody lives and
         * where she works, and the only person who can reach the list is the person who made it.
         * The one id (removing a single row, DISCOVER-8) is scoped to her own list and answers 404
         * for anybody else's.
         */
        Route::get('me/recent-searches', [RecentSearchController::class, 'index']);
        Route::delete('me/recent-searches', [RecentSearchController::class, 'destroy']);
        Route::delete('me/recent-searches/{search}', [RecentSearchController::class, 'destroyOne']);
        Route::get('me/places', [UserPlaceController::class, 'index']);
        Route::post('me/places', [UserPlaceController::class, 'store']);
        Route::patch('me/places/{place}', [UserPlaceController::class, 'update']);
        Route::delete('me/places/{place}', [UserPlaceController::class, 'destroy']);

        /*
         * Seat requests and bookings (Chapter 6).
         *
         * 🔴 **Passenger verification was REMOVED here** (Feature 02 v3: "No passenger
         * verification. Passenger can book without ID verification", confirmed as a product
         * decision). These routes used to sit behind `verified:government_id`.
         *
         * The comment that stood here argued the opposite — "looking at commutes is how someone
         * decides whether Rafeeq is worth verifying for, but getting into a stranger's car is
         * not" — and it is worth saying plainly what replaced that reasoning rather than deleting
         * it quietly, because it was not a bad argument. What changed is WHO is relied on to make
         * the judgement:
         *
         *   - the DRIVER approves every single seat request by hand, and she sees the passenger's
         *     trust level and verified levels before she does. That approval is now the check.
         *   - a driver who wants more can still set her own `min_trust_level`, which is a HARD
         *     filter, so "verified passengers only" remains available to anybody who wants it —
         *     as her choice rather than the platform's blanket rule.
         *
         * 🔒 What did NOT get cheaper: the DRIVER side. Publishing and starting a commute still
         * require `verified:government_id` plus an admin-approved driver profile and a verified
         * vehicle — see the `driver` and `commutes` groups above. The asymmetry is deliberate: the
         * person carrying strangers is checked, the person riding is vouched for by the driver who
         * agreed to carry her.
         *
         * The driver-side routes in this block (`driver/seat-requests`, `driver/bookings`,
         * `driver/balance`, `driver/pickup-requests`) lost the middleware too, and keep working
         * exactly as before: each one is scoped to a commute the caller owns, and owning a
         * published commute already requires an approved driver profile, which already requires
         * this verification. The gate was redundant there and only ever bit passengers.
         */
        Route::post('commutes/{commute}/seat-requests', [SeatRequestController::class, 'store']);
        Route::get('seat-requests', [SeatRequestController::class, 'index']);
        Route::get('seat-requests/{seatRequest}', [SeatRequestController::class, 'show']);
        Route::patch('seat-requests/{seatRequest}', [SeatRequestController::class, 'updatePoints']);

        /*
         * Seats offered to her while she waits (Feature 03 v3).
         *
         * 🔒 Both are scoped to her own waiting requests, and a miss is a 404 rather than a 403 —
         * a 403 would confirm the id exists, which turns this into an oracle for who is waiting on
         * which commute.
         */
        Route::get('seat-offers', [SeatOfferController::class, 'index']);
        Route::get('seat-offers/{offer}', [SeatOfferController::class, 'show']);
        Route::post('seat-offers/groups/{group}/accept', [SeatOfferController::class, 'acceptGroup'])->middleware('idempotent');
        Route::post('seat-offers/groups/{group}/decline', [SeatOfferController::class, 'declineGroup'])->middleware('idempotent');
        Route::post('seat-offers/{offer}/accept', [SeatOfferController::class, 'accept'])->middleware('idempotent');

        /*
         * Her two answers to a waiting list, both of which cost her nothing (Feature 03 v5 §8).
         *
         * 🔴 `decline` ends ONE offer and `availability` excludes her from ONE day. Neither ends
         * her membership, and that restraint is the requirement rather than an implementation
         * detail: a single inconvenient Tuesday must not cost a woman a place she waited weeks for
         * and have her ask the driver to approve her all over again.
         */
        Route::post('seat-offers/{offer}/decline', [SeatOfferController::class, 'decline'])->middleware('idempotent');
        Route::patch('seat-requests/{seatRequest}/availability', [SeatRequestController::class, 'availability']);

        Route::delete('seat-requests/{seatRequest}', [SeatRequestController::class, 'withdraw']);
        Route::post('seat-requests/{seatRequest}/seen', [SeatRequestController::class, 'seen']);
        Route::delete('seat-requests/{seatRequest}/waitlist/{weekday}', [WaitlistController::class, 'leaveDay']);

        Route::get('my-bookings', [BookingController::class, 'mine']);
        Route::post('bookings/{booking}/seat-move/decline', [SeatMoveController::class, 'decline'])->middleware('idempotent');
        Route::get('bookings/{booking}', [BookingController::class, 'show']);
        Route::patch('bookings/{booking}/cancel', [BookingController::class, 'cancel']);
        // TRIPS-18: what cancelling her seat now would cost her, before she confirms.
        Route::get('bookings/{booking}/cancel-preview', [BookingController::class, 'cancelPreview']);
        Route::post('bookings/{booking}/attendance', [BookingController::class, 'attendance'])->middleware('idempotent');
        Route::post('bookings/{booking}/skip', [BookingController::class, 'skip'])->middleware('idempotent');
        // TRIPS-17: her note to her driver about where she waits.
        Route::patch('bookings/{booking}/pickup-note', [BookingController::class, 'updatePickupNote']);

        /*
         * The passenger's safety exit (Feature 03 v5): she is in the car and wants out before her
         * drop-off.
         *
         * 🔴 Hers alone, and it asks for nothing — no reason, no driver confirmation, no window. A
         * flow that needed the driver's agreement would need it from the person she may be getting
         * away from. Her access to the car's live position ends with the booking.
         */
        Route::get('bookings/{booking}/end-early-preview', [BookingController::class, 'endEarlyPreview']);
        Route::post('bookings/{booking}/end-early', [BookingController::class, 'endEarly']);

        /*
         * Walking away from a journey the driver never came for (Feature 03 v5 §241).
         *
         * 🔴 She could always cancel. What it cost her was a fee, a line in the cancellation
         * history a future driver reads, and a mark on her reliability record — for a morning
         * somebody else ruined. This moves all three to the driver.
         *
         * 🔒 Entitlement is the SERVER's finding, from facts it owns: the run has not set off after
         * its departure, or the car has already reached a stop beyond hers. A `delayed: true` in a
         * body would be a free cancellation for the asking, paid for by a driver who was on time.
         */
        Route::post('bookings/{booking}/exit-without-fee', [BookingController::class, 'exitWithoutFee']);
        Route::post('bookings/{booking}/seen', [BookingController::class, 'seen']);
        // TRIP-20: "Did you ask to get off here?" — her answer.
        Route::post('bookings/{booking}/early-drop', [BookingController::class, 'earlyDrop']);

        /*
         * "Find another commute" — what she could still catch, after a morning was taken away from
         * her (Feature 03 v5 §126–128, §441).
         *
         * 🔴 It books NOTHING. v5 says so twice, and it returns the ordinary search's result cards
         * so that asking for a seat on one is the ordinary flow: a woman whose ride just collapsed
         * is the last person who should find she has been put in a stranger's car on her behalf.
         *
         * 🔴 Readable while the booking is still CONFIRMED, which v5 §241 asks for in those words:
         * she has to see what else there is before she gives up a seat on a driver who has not
         * come. The server derives where to search from — there is no safe-stop picker, per §129.
         */
        Route::get('bookings/{booking}/alternatives', [BookingController::class, 'alternatives']);

        /*
         * The Call button beside Message (Feature 03 v5 §247, §426: "call opens device dialer").
         *
         * 🔒 An endpoint rather than a field on the booking, because a booking payload is fetched in
         * lists, cached by clients and logged by proxies — a phone number in it would be disclosed
         * to all of that instead of to the person who asked. Every disclosure writes a security-log
         * line saying who got whose.
         *
         * 🔒 And asymmetric, as v5 specifies: the passenger from booking acceptance, the driver only
         * for the ONE passenger she is approaching and only once she has set off. A driver holding
         * five confirmed bookings does not get five phone numbers for the week.
         */
        Route::get('bookings/{booking}/call', [BookingController::class, 'call']);

        // The driver's side of the same conversation.
        Route::get('driver/seat-requests', [SeatRequestController::class, 'inbox']);
        Route::get('driver/seat-requests/{seatRequest}', [SeatRequestController::class, 'driverShow']);
        Route::post('driver/seat-requests/{seatRequest}/approve', [SeatRequestController::class, 'approve'])->middleware('idempotent');
        Route::post('driver/seat-requests/{seatRequest}/reject', [SeatRequestController::class, 'reject']);
        Route::post('driver/seat-request-groups/{group}/approve', [SeatRequestController::class, 'approveGroup'])->middleware('idempotent');
        Route::post('driver/seat-request-groups/{group}/reject', [SeatRequestController::class, 'rejectGroup']);
        Route::post('driver/seat-requests/{seatRequest}/waitlist', [SeatRequestController::class, 'waitlist']);

        /*
         * The driver's third answer, and the passenger's answer back (Feature 03 v5 §2).
         *
         * 🔴 A structured exchange rather than a conversation, because v5 says "chat is not
         * consent". Two people can agree a street corner in a chat thread and nothing in the
         * system would know: the itinerary would still send her to the original point and a dispute
         * would be settled against a record that disagreed with both of them.
         */
        Route::get('driver/seat-requests/{seatRequest}/counteroffer-options', [SeatRequestController::class, 'counterofferOptions']);
        Route::post('driver/seat-requests/{seatRequest}/counteroffer', [SeatRequestController::class, 'counteroffer']);
        Route::post('seat-requests/{seatRequest}/counteroffer/accept', [SeatRequestController::class, 'acceptCounteroffer'])->middleware('idempotent');
        Route::post('seat-requests/{seatRequest}/counteroffer/keep', [SeatRequestController::class, 'keepCounteroffer'])->middleware('idempotent');
        Route::post('seat-requests/{seatRequest}/counteroffer/decline', [SeatRequestController::class, 'declineCounteroffer']);

        Route::get('driver/trips', [DriverTripController::class, 'index']);
        Route::get('driver/earnings', [DriverEarningsController::class, 'show']);
        Route::get('driver/trips-riders-need', [TripsRidersNeedController::class, 'index']);
        Route::get('driver/trips-riders-need/{clusterKey}', [TripsRidersNeedController::class, 'show']);
        Route::post('driver/trips-riders-need/{clusterKey}/draft', [TripsRidersNeedController::class, 'draft']);
        Route::get('driver/drives', [DriverDrivesController::class, 'show'])->middleware('etag.aggregate:driver_drives');
        Route::get('driver/drives/today', [DriverDrivesController::class, 'today']);
        Route::get('driver/drives/week', [DriverDrivesController::class, 'week']);
        Route::get('driver/bookings', [BookingController::class, 'forDriver']);
        Route::patch('driver/commutes/{commute}/seats', [CommuteController::class, 'changeSeats']);

        Route::get('driver/commutes/{commute}/waitlist/by-day', [WaitlistController::class, 'byDay']);
        Route::delete('driver/waitlist/{seatRequest}', [WaitlistController::class, 'remove']);
        Route::get('driver/commutes/{commute}/swaps/preview', [SwapController::class, 'preview']);
        Route::post('driver/commutes/{commute}/swaps', [SwapController::class, 'store']);
        Route::get('driver/seat-offers', [WaitlistController::class, 'offers']);
        Route::delete('driver/seat-offers/{offer}', [WaitlistController::class, 'withdrawOffer']);

        /*
         * Her map (Feature 03 v5 §3): the ordered stops she actually drives, and what a pending
         * request would add to them.
         *
         * 🔒 Driver-only, and the ownership check is not a formality — the payload carries every
         * confirmed passenger's pickup and drop-off, which is a list of front doors and workplaces.
         * v5 §4 forbids showing those to unrelated passengers.
         */
        Route::get('driver/commute-occurrences/{trip}/navigation-route', [NavigationRouteController::class, 'show']);
        Route::get('driver/seat-requests/{seatRequest}/route-preview', [NavigationRouteController::class, 'preview']);

        Route::get('driver/commutes/{commute}/change-proposals/preview', [ChangeProposalController::class, 'preview']);
        Route::post('driver/commutes/{commute}/change-proposals', [ChangeProposalController::class, 'store']);
        Route::get('driver/change-proposals', [ChangeProposalController::class, 'index']);
        Route::delete('driver/change-proposals/{proposal}', [ChangeProposalController::class, 'destroy']);

        Route::get('change-proposals', [ChangeProposalController::class, 'mine']);
        Route::get('change-proposals/{proposal}', [ChangeProposalController::class, 'show']);
        Route::post('change-proposals/{proposal}/respond', [ChangeProposalController::class, 'respond'])->middleware('idempotent');

        /*
         * The money (PAY-08 → PAY-17, PAY-34 → PAY-37).
         *
         * 🔒 Her debt is hers alone: there is no endpoint at any access level that reads another
         * member's debt. The group statement shows a passenger only her own rows.
         *
         * `account/debt` replaced `driver/balance`: one person has up to two debts (driver side:
         * weekly commission; passenger side: fees), and the screen shows both. Paying is "I paid"
         * with an InstaPay reference; staff confirm it before anything comes off. The upload shares
         * the reports' rate limiter rather than running unthrottled.
         */
        Route::get('account/debt', [DebtController::class, 'show']);
        Route::get('account/debt/statements', [DebtController::class, 'statement']);
        Route::post('account/debt/payments', [DebtController::class, 'storePayment'])->middleware('throttle:safety-reports');
        Route::post('account/debt/entries/{entry}/appeal', [DebtController::class, 'appealFee']);
        Route::post('unpaid-rides/{unpaidRide}/paid', [DebtController::class, 'unpaidRidePaid'])->middleware('idempotent');
        Route::get('groups/{group}/statement', [MoneyController::class, 'groupStatement']);

        /*
         * Custom meeting points. Two ways in, because the schema has two: a
         * passenger still joining proposes against their seat request, and one
         * already riding proposes against their membership (ERD §23.1 added
         * `group_member_id` for exactly that screen).
         *
         * 🔴 The detour is measured by us from the driver's published route, never
         * accepted from the request, and checked against the driver's own
         * `max_detour_minutes` before the proposal is even recorded.
         */
        /*
         * What a meeting point would cost, before anything is created. Screen 13 shows
         * the detour beside the pin while the passenger is still composing the
         * request — the figure is what tells them whether to propose that point at
         * all.
         */
        Route::post('commutes/{commute}/pickup-preview', [PickupPreviewController::class, 'show']);
        Route::post('commutes/{commute}/dropoff-preview', [PickupPreviewController::class, 'dropoff']);

        Route::post('seat-requests/{seatRequest}/pickup-request', [PickupPointRequestController::class, 'storeForSeatRequest']);
        Route::post('groups/{group}/pickup-request', [PickupPointRequestController::class, 'storeForMember']);
        Route::get('pickup-requests', [PickupPointRequestController::class, 'mine']);
        Route::post('pickup-requests/{pickupRequest}/accept-alternative', [PickupPointRequestController::class, 'acceptAlternative']);
        Route::post('pickup-requests/{pickupRequest}/keep-current', [PickupPointRequestController::class, 'keepCurrent']);

        Route::get('driver/pickup-requests', [PickupPointRequestController::class, 'inbox']);
        Route::post('driver/pickup-requests/{pickupRequest}/approve', [PickupPointRequestController::class, 'approve']);
        Route::post('driver/pickup-requests/{pickupRequest}/suggest-alternative', [PickupPointRequestController::class, 'suggestAlternative']);
        Route::post('driver/pickup-requests/{pickupRequest}/reject', [PickupPointRequestController::class, 'reject']);

        /*
         * The group itself (Master Plan §889).
         *
         * 🔒 Every one of these is reachable only by a member of the group in
         * question, and a miss is a 404 rather than a 403. A member list is a set
         * of real first names, trust levels and the days each person reliably
         * travels — which is also when they are not at home. There is no access
         * level at which somebody outside the group can read it.
         */
        Route::get('groups', [GroupController::class, 'index']);
        Route::get('groups/{group}', [GroupController::class, 'show']);
        Route::get('groups/{group}/members', [GroupController::class, 'members']);
        Route::get('groups/{group}/leave-preview', [GroupController::class, 'leavePreview']);
        Route::post('groups/{group}/leave', [GroupController::class, 'leave']);

        Route::get('groups/{group}/absences', [GroupAbsenceController::class, 'index']);
        Route::post('groups/{group}/absences', [GroupAbsenceController::class, 'store']);
        Route::delete('groups/{group}/absences/{absence}', [GroupAbsenceController::class, 'destroy']);

        /*
         * The run itself, while it is happening (Chapter 8).
         *
         * 🔒 Reading and acting are scoped differently, and that split is the
         * chapter's security design: the DRIVER drives the run, so starting,
         * advancing and completing are hers alone — they are statements about what
         * the car is doing. A PASSENGER on the run may read it, because the point of
         * a live trip is that the person waiting can see where it got to. Everybody
         * else gets a 404, a cancelled booking included.
         */
        Route::get('trips/{trip}', [TripController::class, 'show']);
        Route::post('trips/{trip}/start', [TripController::class, 'start'])->middleware('idempotent');
        Route::post('trips/{trip}/status', [TripController::class, 'advance']);
        Route::post('trips/{trip}/complete', [TripController::class, 'complete']);
        Route::get('driver/trips/{trip}/plan', [DriveDayController::class, 'plan']);
        Route::post('bookings/{booking}/live-activity', [LiveActivityController::class, 'storeForBooking']);
        Route::delete('bookings/{booking}/live-activity', [LiveActivityController::class, 'destroyForBooking']);
        Route::post('trips/{trip}/live-activity', [LiveActivityController::class, 'storeForTrip']);
        Route::delete('trips/{trip}/live-activity', [LiveActivityController::class, 'destroyForTrip']);
        Route::get('trips/{trip}/running-late-preview', [DriveDayController::class, 'runningLatePreview']);
        Route::post('trips/{trip}/running-late', [DriveDayController::class, 'runningLate'])->middleware('idempotent');
        Route::get('trips/{trip}/cash', [DriveDayController::class, 'cashSummary']);
        Route::post('trips/{trip}/cash', [DriveDayController::class, 'cash']);
        Route::post('bookings/{booking}/unpaid-report', [DriveDayController::class, 'unpaidReport']);

        /*
         * "Still driving" (Feature 03 v5): pushes back the moment a run she has not closed would
         * be closed for her, by a quarter of an hour, as often as the road needs.
         *
         * ⚠️ A convenience, not a safeguard. A run is only ever closed automatically when nobody is
         * aboard and nobody is still awaiting a decision, so a driver who never taps it still
         * cannot have a journey with people in it ended underneath her.
         */
        Route::post('trips/{trip}/still-driving', [TripController::class, 'stillDriving']);

        /*
         * `Receive Requests During Ride`, per morning (Feature 03 v5 §8, §9).
         *
         * 🔴 Her answer is the first gate on a request made to a car that is already moving, and it
         * is checked before anything is computed: a "no" costs nothing to honour, while the geometry
         * behind "could she still reach you" is the expensive part. The default is YES, which is why
         * the switch shipped before the feature it governs — a "no" first collected on the day the
         * feature arrived would have meant the first mid-journey request reaching a driver who had
         * already refused them.
         *
         * {@see \App\Domains\Booking\Support\DuringRideRequests} for the gate,
         * {@see \App\Domains\Trip\Support\PickupReachability} for what it guards.
         */
        Route::patch('trips/{trip}/receive-requests', [TripController::class, 'receiveRequests']);

        // "Cancel today" — one day off, before it starts; the commute stands (screen 23).
        // C-9: what "Cancel today" would cost him, before he confirms.

        /*
         * "Cancel Active Trip" — she stops a run that has already set off (Feature 03 v5 §123–125).
         *
         * 🔴 A second endpoint rather than a flag on the one above, because v5 opens that section
         * with *"Pause Commute cannot cancel an already-started trip"* and the two acts share
         * almost nothing: this one ends journeys people are inside, carries the heaviest weight in
         * the reliability ledger and may be appealed. One route whose meaning turned on whether the
         * car had moved is how a driver cancels the wrong morning.
         *
         * ⚠️ `PATCH trips/{trip}/advance` cannot do this and now refuses to pretend it can —
         * {@see \App\Domains\Trip\Actions\AdvanceTripAction::execute} on the hole that closed.
         */
        Route::post('trips/{trip}/cancel-active', [TripController::class, 'cancelActive']);

        /*
         * Who actually travelled (decision D18).
         *
         * 🔒 The two halves are deliberately asymmetric and neither side can do the
         * other's. The DRIVER records, because she is the only one who knows who got
         * in. The PASSENGER contests, and that is not a courtesy — it is what makes
         * one party deciding the other's bill acceptable at all (§15.6), which is why
         * the dispute route ships alongside the confirmation and not a phase later.
         */
        Route::get('trips/{trip}/attendance', [AttendanceController::class, 'index']);
        Route::post('trips/{trip}/check-in', [AttendanceController::class, 'checkIn']);
        Route::post('trips/{trip}/no-show', [AttendanceController::class, 'noShow']);

        /*
         * One passenger set down while the run carries on (Feature 03 v5).
         *
         * 🔴 Needed because the itinerary interleaves: somebody dropped at the start of the Mehwar
         * is out of the car twenty minutes before the driver reaches the last stop, and until this
         * existed her booking still read CONFIRMED and she could not rate a ride she had finished.
         * Completing her booking is what enables her rating; the run is not ended.
         */
        Route::post('trips/{trip}/drop-off', [AttendanceController::class, 'dropOff']);

        Route::post('bookings/{booking}/dispute', [AttendanceController::class, 'dispute']);

        /*
         * Waiting at a gate for somebody who is not there yet (screen 41).
         *
         * 🔴 Nothing here ENDS a wait. "She's here" is a check-in and "Mark no-show &
         * depart" is a no-show — both above, and both close the timer as part of the
         * same call. A separate stop route would let the two records disagree, and the
         * disagreement always lands the same way: a timer left running on a passenger
         * who was marked present reads, months later, as somebody abandoned at a gate.
         */
        Route::get('trips/{trip}/wait-timers', [WaitTimerController::class, 'index']);
        Route::post('trips/{trip}/wait-timers', [WaitTimerController::class, 'store']);
        Route::post('trips/{trip}/wait-timers/{booking}/extend', [WaitTimerController::class, 'extend']);

        /*
         * Where the car is (Chapter 8, Live Location).
         *
         * 🔒 The driver REPORTS and a passenger on the run READS the current position.
         * Nobody reads the trail: `trip_locations` is a minute-by-minute record of where
         * a real person was, kept solely because a no-show dispute has no other evidence,
         * and no endpoint at any access level returns it.
         *
         * 🔴 A polling endpoint beside the WebSocket on purpose. The broadcast is the
         * fast path and this is the fallback — a phone on a bad connection at a bus stop
         * is exactly what a live map is for, and exactly where a socket fails to open.
         */
        /*
         * Trip chat (Phase 12, Chapter 11). In the active + verified tier with the bookings
         * themselves: a member on hold keeps their inbox but not new messages.
         */
        Route::get('chat/quick-replies', [ChatController::class, 'quickReplies']);
        Route::get('bookings/{booking}/messages', [ChatController::class, 'index']);
        Route::post('bookings/{booking}/messages', [ChatController::class, 'store'])
            ->middleware('throttle:chat-messages');
        Route::post('bookings/{booking}/typing', [ChatController::class, 'typing']);

        /*
         * The same chat on a seat request nobody has answered yet (Feature 03 v5: chat is scoped to
         * the request, the booking or the waiting list).
         *
         * 🔴 The exchange that decides a booking, and it had nowhere to happen: a driver weighing a
         * request could not ask "could you be at the second gate instead?", and a passenger could
         * not ask anything at all about the car she is about to get into.
         *
         * ⚠️ And it is NOT consent. v5 §2 says so in terms — the meeting point moves only through a
         * counteroffer, which is structured and recorded, and a dispute is settled against that
         * rather than against a thread.
         *
         * Same rate limit as the booking thread, because it is the same risk.
         */
        Route::get('seat-requests/{seatRequest}/messages', [ChatController::class, 'requestIndex']);
        Route::post('seat-requests/{seatRequest}/messages', [ChatController::class, 'requestStore'])
            ->middleware('throttle:chat-messages');
        Route::post('seat-requests/{seatRequest}/typing', [ChatController::class, 'requestTyping']);

        Route::post('messages/{message}/report', [ChatController::class, 'report'])
            ->middleware('throttle:safety-reports');

        Route::post('trips/{trip}/location', [TripLocationController::class, 'store']);
        Route::get('trips/{trip}/location', [TripLocationController::class, 'show']);
    });
});
