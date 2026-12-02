<?php

namespace App\Domains\Shared\Support;

enum ErrorCode: string
{
    case BadRequest = 'BAD_REQUEST';
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case Conflict = 'CONFLICT';
    case Gone = 'GONE';
    /**
     * This app version must be updated before it can be used (App versions page). Only ever sent
     * when the request carries X-App-Platform and X-App-Version; GET /app/version gives the link.
     */
    case AppUpdateRequired = 'APP_UPDATE_REQUIRED';
    case PageExpired = 'PAGE_EXPIRED';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case ServerError = 'SERVER_ERROR';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';

    // ---- Authentication & identity (Chapter 2) -------------------------
    // Distinct codes so the app can show the right screen and the right
    // recovery affordance. None of them ever reveals whether an account
    // exists for the phone number (scenario D).
    case OtpChallengeNotFound = 'AUTH_OTP_CHALLENGE_NOT_FOUND';
    case OtpInvalid = 'AUTH_OTP_INVALID';
    case OtpExpired = 'AUTH_OTP_EXPIRED';
    case OtpMaxAttempts = 'AUTH_OTP_MAX_ATTEMPTS';
    // AUTH-08: the number is locked for this purpose until `fields.lockedUntil`.
    case OtpLocked = 'AUTH_OTP_LOCKED';
    case OtpResendCooldown = 'AUTH_OTP_RESEND_COOLDOWN';
    case OtpMaxResends = 'AUTH_OTP_MAX_RESENDS';
    case OtpDeliveryFailed = 'AUTH_OTP_DELIVERY_FAILED';
    case PhoneInvalid = 'AUTH_PHONE_INVALID';
    case SessionInvalid = 'AUTH_SESSION_INVALID';
    case SessionExpired = 'AUTH_SESSION_EXPIRED';
    case SessionReuseDetected = 'AUTH_SESSION_REUSE_DETECTED';
    case DeviceRevoked = 'AUTH_DEVICE_REVOKED';
    case AccountSuspended = 'ACCOUNT_SUSPENDED';
    case ProfileIncomplete = 'ACCOUNT_PROFILE_INCOMPLETE';

    // ---- Verification & documents (Phase 3) ----------------------------
    // `VerificationRequired` is the one the app acts on rather than merely
    // displays: it names the levels still missing, so the client can save the
    // intent, route to the Verification Centre, and come back to the same
    // screen afterwards.
    case VerificationRequired = 'VERIFICATION_REQUIRED';
    case VerificationNotSubmittable = 'VERIFICATION_NOT_SUBMITTABLE';
    case VerificationAlreadyApproved = 'VERIFICATION_ALREADY_APPROVED';
    case VerificationAttemptsExhausted = 'VERIFICATION_ATTEMPTS_EXHAUSTED';
    case DocumentUnreadable = 'DOCUMENT_UNREADABLE';
    case DocumentRejectedByScanner = 'DOCUMENT_REJECTED_BY_SCANNER';
    case DocumentKindNotAccepted = 'DOCUMENT_KIND_NOT_ACCEPTED';
    case DocumentDimensionsTooLarge = 'DOCUMENT_DIMENSIONS_TOO_LARGE';
    case OrganizationEmailMismatch = 'ORGANIZATION_EMAIL_MISMATCH';

    // ---- Driver & vehicles (Phase 4, Chapter 3) ------------------------
    case DriverNotEligible = 'DRIVER_NOT_ELIGIBLE';
    /*
     * The week's commission was not paid by its Friday 23:59 (PAY-12). Replaces the 200 EGP
     * `DRIVER_DEBT_LIMIT_REACHED`: there is no cap any more (PAY-15), only the deadline.
     */
    case DriverCommissionOverdue = 'DRIVER_COMMISSION_OVERDUE';
    case DriverApplicationLocked = 'DRIVER_APPLICATION_LOCKED';
    case VehicleLocked = 'VEHICLE_LOCKED';
    case DriverApplicationIncomplete = 'DRIVER_APPLICATION_INCOMPLETE';
    case LicenceExpired = 'DRIVER_LICENCE_EXPIRED';
    case DocumentExpired = 'DOCUMENT_EXPIRED';
    /*
     * One code for every duplicate, whichever field it was. Telling an
     * applicant WHICH of a national id, a licence number or a plate already
     * exists would turn the endpoint into a lookup for whether a given
     * person or car is on the platform — and the honest applicant does not
     * need to know, because for them it means a mistake in what they typed.
     */
    case DriverDuplicateDetected = 'DRIVER_DUPLICATE_DETECTED';
    case VehicleNotAllowed = 'VEHICLE_NOT_ALLOWED';
    case VehicleLimitReached = 'VEHICLE_LIMIT_REACHED';

    // ---- Commutes (Phase 5, Chapter 4) ---------------------------------
    case CommuteNotEditable = 'COMMUTE_NOT_EDITABLE';
    case CommuteIncomplete = 'COMMUTE_INCOMPLETE';
    case CommuteScheduleOverlap = 'COMMUTE_SCHEDULE_OVERLAP';
    case CommuteNotGoing = 'COMMUTE_NOT_GOING';
    case CommuteInvalidTransition = 'COMMUTE_INVALID_TRANSITION';
    case CommuteTripInProgress = 'COMMUTE_TRIP_IN_PROGRESS';
    case CommutePaused = 'COMMUTE_PAUSED';
    case CommuteNotTakingRequests = 'COMMUTE_NOT_TAKING_REQUESTS';
    case CommuteNotPausable = 'COMMUTE_NOT_PAUSABLE';
    case CommuteLive = 'COMMUTE_LIVE';
    case CarChangeDropsRiders = 'CAR_CHANGE_DROPS_RIDERS';
    case UndoExpired = 'UNDO_EXPIRED';
    case IdempotencyKeyReused = 'IDEMPOTENCY_KEY_REUSED';
    case CommuteRouteInvalid = 'COMMUTE_ROUTE_INVALID';
    case CommuteRouteUnavailable = 'COMMUTE_ROUTE_UNAVAILABLE';

    case CommuteAcNotAvailable = 'COMMUTE_AC_NOT_AVAILABLE';

    case WomenOnlyNotAllowed = 'WOMEN_ONLY_NOT_ALLOWED';
    case RequestTooLate = 'REQUEST_TOO_LATE';
    case ChangeTooSoon = 'CHANGE_TOO_SOON';
    case LastRideDateInvalid = 'LAST_RIDE_DATE_INVALID';
    case ReturnNotLinked = 'RETURN_NOT_LINKED';
    case KeepNotAllowed = 'KEEP_NOT_ALLOWED';
    case PlaceKindTaken = 'PLACE_KIND_TAKEN';
    case TooManyDates = 'TOO_MANY_DATES';
    case PhoneTaken = 'PHONE_TAKEN';
    case FieldLocked = 'FIELD_LOCKED';
    case WaitAlreadyExtended = 'WAIT_ALREADY_EXTENDED';
    case RunningLateCap = 'RUNNING_LATE_CAP';
    case RunningLateTooLate = 'RUNNING_LATE_TOO_LATE';
    case UnpaidReportNotAllowed = 'UNPAID_REPORT_NOT_ALLOWED';
    case CashNotTickable = 'CASH_NOT_TICKABLE';
    case CommuteSeatsConflict = 'COMMUTE_SEATS_CONFLICT';
    case CommuteVehicleUnavailable = 'COMMUTE_VEHICLE_UNAVAILABLE';

    /**
     * More seats than the admin approved on the car (C-3, PROF-28). `error.fields.approvedSeats`
     * carries the most that may be offered, so the seat stepper can stop there.
     */
    case CommuteSeatsExceedApproved = 'COMMUTE_SEATS_EXCEED_APPROVED';
    case CommuteArrivalRequired = 'COMMUTE_ARRIVAL_REQUIRED';

    /**
     * The car has not been through the admin's car review, so it has no approved seats yet and no
     * price can be divided by them (F2-6, PROF-28). Nothing for the driver to correct: he waits.
     */
    case VehicleSeatsNotApproved = 'VEHICLE_SEATS_NOT_APPROVED';

    // ---- Seat requests & bookings (Phase 7, Chapter 6) -----------------
    case SeatUnavailable = 'SEAT_UNAVAILABLE';
    case RulesNotAgreed = 'BOOKING_RULES_NOT_AGREED';
    case AlreadyRequested = 'BOOKING_ALREADY_REQUESTED';

    /**
     * A freed seat was offered to everybody waiting, and this offer is no longer live — usually
     * because somebody accepted first (Feature 03 v3: "first eligible server-committed acceptance
     * wins").
     *
     * 🔴 A refusal, but not a fault. `error.fields.status` says which: `taken_by_other` means
     * somebody was quicker, `closed` that the seat stopped existing, `ineligible` that she stopped
     * qualifying. Show "somebody was quicker", never "something went wrong".
     */
    case SeatOfferClosed = 'SEAT_OFFER_CLOSED';
    case SwapTooLate = 'SWAP_TOO_LATE';
    case SwapRiderNotBooked = 'SWAP_RIDER_NOT_BOOKED';
    case AlreadyBooked = 'BOOKING_ALREADY_BOOKED';
    case BookingDeadlinePassed = 'BOOKING_DEADLINE_PASSED';
    case SeatRequestNotPending = 'SEAT_REQUEST_NOT_PENDING';
    case SeatRequestGrouped = 'SEAT_REQUEST_GROUPED';

    /**
     * The other party's phone number is not available to this caller right now (Feature 03 v5 §426).
     *
     * 🔒 A state refusal, not a permission error, and the state is the gate: a passenger may call
     * from the moment her seat is confirmed, a driver only the one passenger she is approaching and
     * only once she has set off. `error.fields.reason` says which — `booking_not_live`,
     * `trip_not_started` or `not_next_pickup` — so a client can explain rather than grey a button
     * out with no reason.
     */
    case CallNotAvailable = 'CALL_NOT_AVAILABLE';

    /**
     * A car that is already on the road can no longer collect her (Feature 03 v5 §148 and
     * seat-allocation point 8, which name `PICKUP_UNREACHABLE`).
     *
     * 🔴 Measured, never guessed: `error.fields.reachability` says which — `already_passed` (the
     * car is further along her route than her stop), `would_break_promise` (the detour no longer
     * fits before the arrival the people aboard were promised), `detour_too_long`,
     * `position_unknown` or `route_unknown`. v5 forbids a fixed time limit for exactly this
     * reason: a clock would close an offer on a run crawling five minutes from her gate and keep
     * one open on a run that had passed her street.
     */
    case PickupUnreachable = 'PICKUP_UNREACHABLE';

    /**
     * She is trying to manage a waiting-list membership on a request that is not on a waiting list
     * (Feature 03 v5 §8: `Available Today` lives "on standby management").
     *
     * A request still awaiting the driver's answer, or one already seated, has nothing for this
     * switch to govern — the fan-out it would filter only ever looks at waitlisted requests.
     */
    case SeatRequestNotWaitlisted = 'SEAT_REQUEST_NOT_WAITLISTED';
    case WaitlistFull = 'BOOKING_WAITLIST_FULL';
    case BookingNotCancellable = 'BOOKING_NOT_CANCELLABLE';
    case BookingNotEnded = 'BOOKING_NOT_ENDED';
    case DemandExists = 'DEMAND_EXISTS';
    case CannotBookOwnCommute = 'BOOKING_OWN_COMMUTE';

    /**
     * A seat request on a women-only commute from an account whose gender is not `woman` (Feature
     * 03 C-11, BOOK-31).
     *
     * Women-only commutes are shown to everybody now, so this is an answer rather than a secret:
     * the commute is visible with `womenOnly: true`, and only a woman may ask for a seat on it.
     */
    case SeatRequestWomenOnly = 'SEAT_REQUEST_WOMEN_ONLY';

    /**
     * Editing or pausing a saved demand that is no longer live — cancelled or expired (Feature 03
     * S-4). Save a new one instead.
     */
    case CommuteDemandNotEditable = 'COMMUTE_DEMAND_NOT_EDITABLE';
    case RecurringDaysNotOffered = 'BOOKING_RECURRING_DAYS_NOT_OFFERED';

    /**
     * The beta is cash only (P-4, PAY-01). `online` stays in the enum for when a provider exists,
     * and is refused until then rather than accepted and never collected.
     */
    case PaymentTypeNotAvailable = 'PAYMENT_TYPE_NOT_AVAILABLE';

    /*
     * ---- The passenger's two required points (Feature 03 v5 §2) ---------
     *
     * Each is fixed by choosing different points, so all three are 422.
     */

    /** Pickup and drop-off are the same place, so there is no journey to carry her on. */
    case SeatRequestPointsSame = 'SEAT_REQUEST_POINTS_SAME';

    /**
     * The drop-off comes before the pickup along this commute's route — she is asking to travel
     * against its direction. v5 §2: "Validate travel direction/order ... server-side."
     */
    case SeatRequestPointsOutOfOrder = 'SEAT_REQUEST_POINTS_OUT_OF_ORDER';

    /** She named a driver suggestion that this commute does not advertise. */
    case SeatRequestSuggestionUnknown = 'SEAT_REQUEST_SUGGESTION_UNKNOWN';

    /*
     * ---- The schedule lock (Feature 03 v5) ---------------------
     */

    /**
     * The day's arrangements froze: it departs within the lock window and somebody has planned
     * around them.
     */
    case ScheduleLocked = 'COMMUTE_SCHEDULE_LOCKED';

    /**
     * One more rider would push the day's promised arrival past what the people already on board
     * were promised. v5: "New bookings after lock only when compatible with frozen commitments."
     */
    case BookingBreaksFrozenPromise = 'BOOKING_BREAKS_FROZEN_PROMISE';

    /**
     * Inside the lock, one more rider would move a passenger already on board to a pickup time more
     * than five minutes from the one she was given (owner decision 18). Fields: `maxShiftMinutes`,
     * `allowedShiftMinutes`, `lockedFrom`. Names nobody.
     */
    case BookingMovesFrozenPickup = 'BOOKING_MOVES_FROZEN_PICKUP';

    /*
     * ---- Changing a commute people have booked (Feature 03 v5 §6) -------
     */

    /**
     * She already has a proposal out on this commute.
     *
     * Two at once would ask the same passenger about two different mornings with no way to say
     * which won, and whichever reached unanimity first would silently invalidate the other's
     * comparison. v5's editor is one combined request for that reason: she revises the one she has.
     */
    case ChangeProposalAlreadyOpen = 'CHANGE_PROPOSAL_ALREADY_OPEN';

    /** It has been applied, withdrawn or expired, so there is nothing left to answer or revise. */
    case ChangeProposalNotLive = 'CHANGE_PROPOSAL_NOT_LIVE';

    // ---- Custom pickup points (Phase 7) --------------------------------
    case PickupDetourTooLong = 'PICKUP_DETOUR_TOO_LONG';
    case PickupAlreadyRequested = 'PICKUP_ALREADY_REQUESTED';
    case PickupRequestNotPending = 'PICKUP_REQUEST_NOT_PENDING';
    case PickupNotOnCommute = 'PICKUP_NOT_ON_COMMUTE';

    // ---- Groups (Phase 7) ----------------------------------------------
    case GroupNotActive = 'GROUP_NOT_ACTIVE';
    case GroupNoticeAlreadyGiven = 'GROUP_NOTICE_ALREADY_GIVEN';
    case GroupDriverCannotLeave = 'GROUP_DRIVER_CANNOT_LEAVE';
    case AbsenceOverlaps = 'GROUP_ABSENCE_OVERLAPS';
    case AbsenceTooLong = 'GROUP_ABSENCE_TOO_LONG';

    // ---- Trip lifecycle (Phase 9, Chapter 8) ---------------------------
    case TripAlreadyStarted = 'TRIP_ALREADY_STARTED';
    case TripNotStarted = 'TRIP_NOT_STARTED';
    case TripInvalidTransition = 'TRIP_INVALID_TRANSITION';
    case TripNotCancellable = 'TRIP_NOT_CANCELLABLE';
    case TripDayTaken = 'TRIP_DAY_TAKEN';
    case TripTooEarlyToStart = 'TRIP_TOO_EARLY_TO_START';
    case AttendanceNotConfirmable = 'ATTENDANCE_NOT_CONFIRMABLE';
    case AttendanceDisputeWindowClosed = 'ATTENDANCE_DISPUTE_WINDOW_CLOSED';
    case AttendanceNotDisputable = 'ATTENDANCE_NOT_DISPUTABLE';
    case AttendanceAlreadyDisputed = 'ATTENDANCE_ALREADY_DISPUTED';
    case AttendanceDisputeNotOpen = 'ATTENDANCE_DISPUTE_NOT_OPEN';
    case WaitTimerAlreadyRunning = 'WAIT_TIMER_ALREADY_RUNNING';
    case WaitTimerNotRunning = 'WAIT_TIMER_NOT_RUNNING';
    case NoShowTooEarly = 'NO_SHOW_TOO_EARLY';
    case NoArrivalMarked = 'NO_ARRIVAL_MARKED';

    /**
     * "I've arrived" from further than `trip.arrival_radius_meters` from THIS passenger's pickup
     * (TRIP-10). Carries `distanceMeters` so the driver's screen can say how far she still is.
     */
    case NotAtPickup = 'NOT_AT_PICKUP';
    case NoRecentLocation = 'NO_RECENT_LOCATION';

    // ---- Ratings (Phase 10, Chapter 9) ---------------------------------
    case RatingWindowClosed = 'RATING_WINDOW_CLOSED';
    case RatingAlreadySubmitted = 'RATING_ALREADY_SUBMITTED';
    case RatingNotEditable = 'RATING_NOT_EDITABLE';
    case TripNotRateable = 'TRIP_NOT_RATEABLE';
    case ReviewAlreadyReported = 'REVIEW_ALREADY_REPORTED';

    // ---- Safety (Phase 11, Chapter 10) ---------------------------------
    case SosAlreadyResolved = 'SOS_ALREADY_RESOLVED';
    case EmergencyContactLimitReached = 'EMERGENCY_CONTACT_LIMIT_REACHED';
    case EmergencyContactDuplicate = 'EMERGENCY_CONTACT_DUPLICATE';
    case EmergencyContactSelf = 'EMERGENCY_CONTACT_SELF';
    case CannotBlockSelf = 'CANNOT_BLOCK_SELF';
    case AlreadyBlocked = 'ALREADY_BLOCKED';
    case IncidentNotReportable = 'INCIDENT_NOT_REPORTABLE';
    case IncidentEvidenceLimitReached = 'INCIDENT_EVIDENCE_LIMIT_REACHED';
    case IncidentClosed = 'INCIDENT_CLOSED';
    case LiveShareAlreadyEnded = 'LIVE_SHARE_ALREADY_ENDED';
    // Feature 03 files X-7, SAFE-08: more than 24 hours since that journey ended.
    case ReportWindowClosed = 'REPORT_WINDOW_CLOSED';

    // ---- Notifications (Phase 12, Chapter 11) --------------------------
    case NotificationGroupLocked = 'NOTIFICATION_GROUP_LOCKED';
    case ChatNotOpen = 'CHAT_NOT_OPEN';
    case ChatContactInfoNotAllowed = 'CHAT_CONTACT_INFO_NOT_ALLOWED';

    // ---- Debt and settlement (PAY-08 → PAY-19, PAY-34) ----------------
    // A payment towards a debt when there is nothing to pay.
    case DebtNothingOwed = 'DEBT_NOTHING_OWED';
    // Dashboard only: the payment was already confirmed or rejected by somebody else.
    case DebtPaymentNotPending = 'DEBT_PAYMENT_NOT_PENDING';
    // Dashboard only: a coupon needs a fee that was actually collected, from the other side.
    case CouponNotAllowed = 'COUPON_NOT_ALLOWED';
    // A passenger suspended for debt may not book until she pays (PAY-17, PAY-46).
    case RidingSuspendedForDebt = 'RIDING_SUSPENDED_FOR_DEBT';
    // Dashboard only: the appeal was already decided, or was never made.
    case FeeAppealNotOpen = 'FEE_APPEAL_NOT_OPEN';
    // Dashboard only: the suspension appeal was already decided (F1-3).
    case SuspensionAppealNotOpen = 'SUSPENSION_APPEAL_NOT_OPEN';
    // The early-drop question was not asked on this booking, or she already answered (TRIP-20).
    case EarlyDropNotAsked = 'EARLY_DROP_NOT_ASKED';
    // A reliability appeal or a review report that was already decided (testing calls).
    case AppealNotPending = 'APPEAL_NOT_PENDING';
    case ReviewReportNotPending = 'REVIEW_REPORT_NOT_PENDING';
    // A car that cannot be removed: it is the active one, or a commute still names it (testing calls).
    case VehicleIsActive = 'VEHICLE_IS_ACTIVE';
    case VehicleInUse = 'VEHICLE_IN_USE';

    // ---- Account deletion (F1-4, PROF-31) ------------------------------
    // She owes money on either side; `error.fields.debtPiastres` is how much.
    case AccountHasDebt = 'ACCOUNT_HAS_DEBT';
    // A trip she rides or drives is inside the fee window; `error.fields.bookingIds` are the seats.
    case AccountHasTripInFeeWindow = 'ACCOUNT_HAS_TRIP_IN_FEE_WINDOW';

    // ---- Admin dashboard (Chapter 12) ----------------------------------
    case AdminCredentialsInvalid = 'ADMIN_CREDENTIALS_INVALID';
    case AdminMfaNotEnrolled = 'ADMIN_MFA_NOT_ENROLLED';
    case AdminMfaRequired = 'ADMIN_MFA_REQUIRED';

    /*
     * Safety cases, from the operator's side (Phase 13). Only the dashboard can raise these —
     * they live with the Admin domain's Actions, outside the /v1 contract (decision D4).
     */
    case SosAlreadyAcknowledged = 'SOS_ALREADY_ACKNOWLEDGED';
    case SosNotAcknowledged = 'SOS_NOT_ACKNOWLEDGED';
    case IncidentTransitionNotAllowed = 'INCIDENT_TRANSITION_NOT_ALLOWED';
    case MemberNotActive = 'MEMBER_NOT_ACTIVE';
    case MemberNotSuspended = 'MEMBER_NOT_SUSPENDED';
    case BookingNotRateable = 'BOOKING_NOT_RATEABLE';
    case EscortAlreadyArmed = 'ESCORT_ALREADY_ARMED';
    case EscortNotActive = 'ESCORT_NOT_ACTIVE';

    case TestNumberOnly = 'TEST_NUMBER_ONLY';
    case OtpNotRequested = 'OTP_NOT_REQUESTED';
    case FaultLimitReached = 'FAULT_LIMIT_REACHED';
    case TestTripInProgress = 'TRIP_IN_PROGRESS';
    case RequestStillPending = 'REQUEST_STILL_PENDING';
    case BookingNotCancelled = 'BOOKING_NOT_CANCELLED';
    case DriverNotApproved = 'DRIVER_NOT_APPROVED';

    public function defaultStatus(): int
    {
        return match ($this) {
            self::BadRequest => 400,
            self::Unauthenticated => 401,
            self::Forbidden => 403,
            self::NotFound => 404,
            self::MethodNotAllowed => 405,
            self::Conflict => 409,
            self::Gone,
            self::UndoExpired => 410,
            self::IdempotencyKeyReused => 422,
            self::AppUpdateRequired => 426,
            self::PageExpired => 419,
            self::PayloadTooLarge => 413,
            self::ValidationFailed => 422,
            self::TooManyRequests => 429,
            self::ServerError => 500,
            self::ServiceUnavailable,
            self::CommuteRouteUnavailable => 503,

            // A wrong/expired code is a failed authentication attempt (401),
            // not a malformed request — the payload was perfectly well formed.
            self::OtpInvalid,
            self::OtpExpired,
            self::SessionInvalid,
            self::SessionExpired,
            self::SessionReuseDetected,
            self::DeviceRevoked => 401,

            self::OtpChallengeNotFound => 404,
            self::PhoneInvalid => 422,
            self::OtpMaxAttempts,
            self::OtpLocked,
            self::OtpResendCooldown,
            self::OtpMaxResends => 429,
            self::OtpDeliveryFailed => 503,
            // 403, not 401: the caller IS authenticated, they are just not
            // allowed through. A 401 would make the app throw away a valid
            // session and loop back to the phone screen.
            self::AccountSuspended,
            self::ProfileIncomplete,
            // 403: the caller is who they say they are and is simply not
            // allowed through yet. A 401 would make the app throw away a
            // perfectly good session and start over at the phone screen.
            self::VerificationRequired => 403,

            self::VerificationAlreadyApproved => 409,
            self::VerificationAttemptsExhausted => 429,
            self::VerificationNotSubmittable,
            self::DocumentUnreadable,
            self::DocumentRejectedByScanner,
            self::DocumentKindNotAccepted,
            /*
             * 422 rather than 413. A 413 is about the number of bytes, and these bytes are fine —
             * it is the picture inside them that is too many pixels to open. The person's move is
             * to send a smaller image, and the limit is in `error.fields` so a client can say so.
             */
            self::DocumentDimensionsTooLarge,
            self::OrganizationEmailMismatch,
            self::DriverApplicationIncomplete,
            self::LicenceExpired,
            self::DocumentExpired,
            self::VehicleNotAllowed => 422,

            // 403: the account is fine, this person just may not do it yet.
            self::DriverNotEligible => 403,

            // 403: a week's commission is unpaid past its Friday (PAY-12). Paying (and staff
            // confirming it) lifts the block; existing bookings run meanwhile.
            self::DriverCommissionOverdue => 403,
            // 403: suspended for debt (PAY-46). `error.fields.amountOwedPiastres` is what lifts it.
            self::RidingSuspendedForDebt => 403,

            // 409: a well-formed request her current standing refuses. Paying, or waiting for the
            // trip to pass, is what lifts it — nothing in the request to correct.
            self::AccountHasDebt,
            self::AccountHasTripInFeeWindow => 409,

            self::DriverApplicationLocked,
            self::VehicleLocked,
            self::DriverDuplicateDetected,
            self::VehicleLimitReached,
            self::CommuteNotEditable,
            self::CommuteInvalidTransition,
            self::CommuteTripInProgress,
            self::CommutePaused,
            self::KeepNotAllowed,
            self::PlaceKindTaken,
            self::PhoneTaken,
            self::CommuteNotTakingRequests,
            self::CommuteNotPausable,
            self::CommuteLive,
            self::CarChangeDropsRiders,
            // A conflict, not a validation error: the request is well formed and
            // the seat count is legal — it is the already-booked passengers that
            // make it impossible right now.
            self::CommuteSeatsConflict,
            // 409: the car's review state refuses it; the request itself is fine.
            self::VehicleSeatsNotApproved => 409,

            // 422: fixed by offering fewer seats.
            self::CommuteSeatsExceedApproved,
            self::CommuteArrivalRequired,
            // 422: fixed by choosing cash.
            self::PaymentTypeNotAvailable => 422,

            self::TooManyDates,
            self::FieldLocked,
            self::CommuteIncomplete,
            self::CommuteNotGoing,
            self::CommuteRouteInvalid,
            self::CommuteVehicleUnavailable,
            self::RulesNotAgreed,
            self::BookingDeadlinePassed => 422,

            /*
             * 409, not 422: every one of these is a well-formed request that the
             * CURRENT state refuses. The client should show what happened and
             * re-read, not ask the person to correct their input — there is
             * nothing wrong with what they sent.
             */
            self::SeatUnavailable,
            self::AlreadyRequested,
            // She lost a race, which is a state refusal rather than a bad request.
            self::SeatOfferClosed,
            self::AlreadyBooked,
            self::SeatRequestGrouped,
            self::SeatRequestNotPending,
            self::SeatRequestNotWaitlisted,
            // The booking is real and hers; the gate is the state of the journey.
            self::CallNotAvailable,
            // Nothing wrong with what she sent: the car has simply moved on.
            self::PickupUnreachable,
            self::WaitlistFull,
            self::BookingNotCancellable,
            self::BookingNotEnded,
            self::DemandExists,
            self::PickupAlreadyRequested,
            self::PickupRequestNotPending,
            /*
             * 409, with the group above: both are well-formed requests that the day's CURRENT
             * state refuses. There is nothing for anybody to correct — the clock moved.
             */
            self::ScheduleLocked,
            self::BookingBreaksFrozenPromise,
            self::BookingMovesFrozenPickup,
            // Also state refusals: the proposal's own state, or the commute's, is what says no.
            self::CommuteScheduleOverlap,
            self::ChangeProposalAlreadyOpen,
            self::SwapTooLate,
            self::SwapRiderNotBooked,
            self::ChangeProposalNotLive,
            self::GroupNotActive,
            self::GroupNoticeAlreadyGiven,
            self::WaitAlreadyExtended,
            self::RunningLateTooLate,
            self::UnpaidReportNotAllowed,
            self::CashNotTickable,
            self::AbsenceOverlaps => 409,

            /*
             * 422: unlike the group above, these ARE about what was sent. The
             * point proposed is too far off the driver's route, the days asked
             * for are not days this commute runs, the absence is longer than an
             * absence can be — each is fixed by changing the input.
             */
            self::CommuteAcNotAvailable,
            self::WomenOnlyNotAllowed,
            self::PickupDetourTooLong,
            self::PickupNotOnCommute,
            self::SeatRequestPointsSame,
            self::SeatRequestPointsOutOfOrder,
            self::SeatRequestSuggestionUnknown,
            self::RecurringDaysNotOffered,
            self::RequestTooLate,
            self::ChangeTooSoon,
            self::LastRideDateInvalid,
            self::RunningLateCap,
            self::ReturnNotLinked,
            self::AbsenceTooLong => 422,

            // 403: the account is fine, this particular person may not do this.
            self::CannotBookOwnCommute,
            // 403: the commute is visible to her and the account is fine — this car is not one
            // she may ask to ride in.
            self::SeatRequestWomenOnly,
            self::GroupDriverCannotLeave => 403,

            // 409: a well-formed edit the demand's current state refuses.
            self::CommuteDemandNotEditable => 409,

            /*
             * 409: the same reasoning as the booking group. A driver tapping "start"
             * twice, or confirming a passenger on a run that has finished, sent a
             * perfectly good request that the run's current state refuses. There is
             * nothing for the person to correct.
             */
            self::TripAlreadyStarted,
            self::TripNotStarted,
            self::TripInvalidTransition,
            self::TripNotCancellable,
            self::TripDayTaken,
            self::AttendanceNotConfirmable,
            self::AttendanceNotDisputable,
            self::AttendanceAlreadyDisputed,
            self::AttendanceDisputeNotOpen,
            self::WaitTimerAlreadyRunning,
            self::WaitTimerNotRunning,
            self::NoShowTooEarly,
            self::NoArrivalMarked,
            // 409: the request is fine; where the car is right now is not. Drive closer and tap again.
            self::NotAtPickup,
            self::NoRecentLocation => 409,

            /*
             * 422 for these two, because both are about WHEN: a run started the night
             * before is a request to fix by waiting, and a dispute raised after the
             * window has closed is one the client should not have offered. Neither is
             * resolved by re-reading the state.
             */
            self::TripTooEarlyToStart,
            self::AttendanceDisputeWindowClosed => 422,

            /*
             * 409: each of these is a well-formed request the current state refuses — an SOS
             * already answered, a contact already on the list, somebody already blocked. Nothing
             * for the person to correct.
             */
            /*
             * 409: the rating already exists, or the moment for it has gone. Nothing for the
             * person to correct in what they sent — the state answers for itself.
             */
            self::RatingAlreadySubmitted,
            self::RatingWindowClosed,
            self::RatingNotEditable,
            self::ReviewAlreadyReported,

            self::SosAlreadyResolved,
            self::EmergencyContactDuplicate,
            self::AlreadyBlocked,
            self::LiveShareAlreadyEnded,
            /*
             * 409 rather than 403: the case is finished, which is a state and not a permission. The
             * client's move is to file a new report, not to retry with different credentials — and
             * that distinction is the whole reason this is not a generic Forbidden.
             */
            self::IncidentClosed,
            // 409: the time to report that journey has passed — a state, like a closed rating window.
            self::ReportWindowClosed => 409,

            // 422: about what was sent. The list is full, or the report has nothing to attach to.
            self::EmergencyContactLimitReached,
            self::EmergencyContactSelf,
            self::IncidentEvidenceLimitReached,
            self::IncidentNotReportable,
            // 422: the journey itself cannot be rated — it was cancelled, or it has not happened.
            self::TripNotRateable => 422,

            // 403: blocking yourself is not a state, it is a mistake about who you are.
            self::CannotBlockSelf => 403,

            // 422: what was sent asks for something the platform does not allow — safety
            // notices cannot be switched off (Chapter 11).
            self::NotificationGroupLocked => 422,

            // 409: the conversation's window is a state — not yet open, already closed. Also
            // what a blocked pair gets, deliberately indistinguishable (SendChatMessageAction).
            self::ChatNotOpen => 409,

            // 422: the message itself is what is refused — a phone number or an email in it.
            self::ChatContactInfoNotAllowed => 422,

            /*
             * 401: a staff sign-in that did not succeed. One code for a wrong
             * password AND a wrong TOTP code, deliberately — distinguishing them
             * tells an attacker their password was right, which is half the answer.
             */
            self::AdminCredentialsInvalid => 401,

            // 403, not 401: these two ARE authenticated as far as the password goes,
            // and are being stopped by the second factor rather than by identity.
            self::AdminMfaNotEnrolled,
            self::AdminMfaRequired => 403,

            /*
             * 409: two operators on one case, or a step taken out of order. Nothing about the
             * request is wrong — the case moved underneath the page, and the answer is to look
             * at it again.
             */
            self::SosAlreadyAcknowledged,
            self::SosNotAcknowledged,
            self::IncidentTransitionNotAllowed,
            // Somebody else already put this account on hold, or already lifted it.
            self::MemberNotActive,
            self::MemberNotSuspended,
            self::BookingNotRateable,
            // The corridor is already watched, or the watch already ended.
            self::EscortAlreadyArmed,
            self::EscortNotActive,
            // The state of the money, not a permission: nothing owed, a payment already decided,
            // a fee that cannot back a coupon.
            self::DebtNothingOwed,
            self::DebtPaymentNotPending,
            self::CouponNotAllowed,
            self::FeeAppealNotOpen,
            self::SuspensionAppealNotOpen,
            self::AppealNotPending,
            self::ReviewReportNotPending,
            self::VehicleIsActive,
            self::VehicleInUse,
            self::EarlyDropNotAsked => 409,

            self::TestNumberOnly,
            self::DriverNotApproved => 403,
            self::OtpNotRequested,
            self::FaultLimitReached,
            self::TestTripInProgress,
            self::RequestStillPending,
            self::BookingNotCancelled => 409,
        };
    }

    public function message(): string
    {
        return __('errors.'.$this->value);
    }

    /**
     * Anything unmapped falls back by status class, never straight to
     * SERVER_ERROR: a 4xx labelled "something went wrong on our side" tells
     * the client to retry a request that will never succeed.
     */
    public static function fromHttpStatus(int $status): self
    {
        return match ($status) {
            400 => self::BadRequest,
            401 => self::Unauthenticated,
            403 => self::Forbidden,
            404 => self::NotFound,
            405 => self::MethodNotAllowed,
            409 => self::Conflict,
            410 => self::Gone,
            413 => self::PayloadTooLarge,
            419 => self::PageExpired,
            422 => self::ValidationFailed,
            429 => self::TooManyRequests,
            503 => self::ServiceUnavailable,
            default => $status >= 400 && $status < 500 ? self::BadRequest : self::ServerError,
        };
    }
}
