<?php

return [
    'BAD_REQUEST' => 'The request could not be processed.',
    'VALIDATION_FAILED' => 'The given data was invalid.',
    'UNAUTHENTICATED' => 'Authentication is required.',
    'FORBIDDEN' => 'You are not authorized to perform this action.',
    'NOT_FOUND' => 'The requested resource was not found.',
    'METHOD_NOT_ALLOWED' => 'This method is not allowed for this endpoint.',
    'CONFLICT' => 'This request conflicts with the current state.',
    'APP_UPDATE_REQUIRED' => 'This version of YuGo is no longer supported. Please update the app to continue.',
    'GONE' => 'This resource is no longer available.',
    'PAGE_EXPIRED' => 'Your session expired. Please try again.',
    'PAYLOAD_TOO_LARGE' => 'The uploaded file is too large.',
    'TOO_MANY_REQUESTS' => 'Too many requests. Please try again later.',
    'SERVER_ERROR' => 'Something went wrong. Please try again later.',
    'SERVICE_UNAVAILABLE' => 'The service is temporarily unavailable. Please try again shortly.',

    // Authentication & identity. These messages are shown to the person, so
    // they never state whether an account exists for the number.
    'AUTH_OTP_CHALLENGE_NOT_FOUND' => 'This verification request is no longer available. Please request a new code.',
    'AUTH_OTP_INVALID' => 'The code you entered is incorrect.',
    'AUTH_OTP_EXPIRED' => 'This code has expired. Please request a new one.',
    'AUTH_OTP_MAX_ATTEMPTS' => 'Too many incorrect attempts. Please request a new code.',
    'AUTH_OTP_LOCKED' => 'Too many incorrect codes. You can try again in a few minutes.',
    'AUTH_OTP_RESEND_COOLDOWN' => 'Please wait a moment before requesting another code.',
    'AUTH_OTP_MAX_RESENDS' => 'You have requested too many codes. Please try again later.',
    'AUTH_OTP_DELIVERY_FAILED' => 'We could not send the code right now. Please try again shortly.',
    'AUTH_PHONE_INVALID' => 'Please enter a valid Egyptian mobile number.',
    'AUTH_SESSION_INVALID' => 'Your session is no longer valid. Please sign in again.',
    'AUTH_SESSION_EXPIRED' => 'Your session has expired. Please sign in again.',
    'AUTH_SESSION_REUSE_DETECTED' => 'For your security, all sessions were signed out. Please sign in again.',
    'AUTH_DEVICE_REVOKED' => 'This device no longer has access. Please sign in again.',
    'ACCOUNT_SUSPENDED' => 'Your account is currently suspended.',
    'ACCOUNT_PROFILE_INCOMPLETE' => 'Please finish setting up your profile first.',

    // Verification. These are read out loud to the person, so they say what to
    // do next rather than what went wrong internally.
    'VERIFICATION_REQUIRED' => 'Please complete verification to continue.',
    'VERIFICATION_NOT_SUBMITTABLE' => 'Some required documents are still missing or being checked.',
    'VERIFICATION_ALREADY_APPROVED' => 'This step is already verified.',
    'VERIFICATION_ATTEMPTS_EXHAUSTED' => 'You have tried this too many times. Our team will take a look.',
    'DOCUMENT_UNREADABLE' => 'We could not read that image. Please take a clear, uncropped photo and try again.',
    'DOCUMENT_DIMENSIONS_TOO_LARGE' => 'That image is too large for us to process. Please send a smaller one.',
    'DOCUMENT_REJECTED_BY_SCANNER' => 'That file could not be accepted. Please upload a photo taken with your camera.',
    'DOCUMENT_KIND_NOT_ACCEPTED' => 'That document is not part of this step.',
    'ORGANIZATION_EMAIL_MISMATCH' => 'That email does not belong to the organization you selected.',

    // Driver application. The duplicate message is deliberately vague about
    // WHICH detail matched — see the note on the error code.
    'DRIVER_COMMISSION_OVERDUE' => 'Your commission for a past week is still unpaid, so you cannot publish a commute or accept new riders until it is paid. Your booked rides continue. Pay through InstaPay from the Payments screen.',
    'DRIVER_NOT_ELIGIBLE' => 'Your driver account can\'t do this right now.',
    'DRIVER_CANNOT_APPLY' => 'You cannot apply to drive yet.',
    'DRIVER_SUSPENDED' => 'Your driving is suspended, so you can\'t do this right now.',
    'DRIVER_APPLICATION_LOCKED' => 'Your application is being reviewed and cannot be changed. Withdraw it first if you need to make a correction.',
    'VEHICLE_LOCKED' => "Your car is being reviewed and can't be changed right now. You can change it once the review is done.",
    'DRIVER_APPLICATION_INCOMPLETE' => 'Some required details or documents are still missing.',
    'DOCUMENT_EXPIRED' => 'This paper has ended. Retake it with the renewed one.',
    'DRIVER_LICENCE_EXPIRED' => 'Your licence isn\'t valid. Renew it to continue.',
    'DRIVER_LICENCE_MINIMUM_VALIDITY' => 'Your licence must be valid for at least :days more days.',
    'DRIVER_DUPLICATE_DETECTED' => 'Some of these details are already registered. Please check what you entered, or contact support.',
    'VEHICLE_NOT_ALLOWED' => 'This vehicle does not meet the requirements.',
    'VEHICLE_LIMIT_REACHED' => 'You have reached the maximum number of vehicles.',

    // Commutes.
    'COMMUTE_NOT_EDITABLE' => 'This commute cannot be changed in its current state.',
    'COMMUTE_INCOMPLETE' => 'Some required details are still missing.',
    'COMMUTE_SCHEDULE_OVERLAP' => 'This commute\'s times clash with another of your commutes. Pick a time after the other one arrives.',
    'COMMUTE_NOT_GOING' => 'Only a Going commute can have a return trip.',
    'COMMUTE_INVALID_TRANSITION' => 'That change is not possible from the commute’s current state.',
    'COMMUTE_PAUSED' => 'This commute is paused. Resume it to accept requests.',
    'SEAT_REQUEST_GROUPED' => 'Both ways were asked together. Answer them together.',
    'CHANGE_TOO_SOON' => 'Your riders need more notice for this change. Pick a later start date.',
    'LAST_RIDE_DATE_INVALID' => 'Pick one of your own upcoming rides as your last ride.',
    'REQUEST_TOO_LATE' => 'It is too close to the pickup to ask. Pick another ride.',
    'RETURN_NOT_LINKED' => 'This trip has no way back to book with it.',
    'WAIT_ALREADY_EXTENDED' => 'You already waited 2 more minutes for this rider.',
    'RUNNING_LATE_CAP' => 'You can run late by 30 minutes at most in total.',
    'RUNNING_LATE_TOO_LATE' => 'Every rider has been picked up already.',
    'UNPAID_REPORT_NOT_ALLOWED' => 'You can no longer report this ride as unpaid.',
    'CASH_NOT_TICKABLE' => 'This rider did not ride with you, so there is nothing to collect.',
    'KEEP_NOT_ALLOWED' => 'The driver asked you to use the new pickup.',
    'PLACE_KIND_TAKEN' => 'You already saved a place of this kind.',
    'TOO_MANY_DATES' => 'Pick at most 5 dates.',
    'PHONE_TAKEN' => 'This number belongs to another account.',
    'FIELD_LOCKED' => 'This can only be changed through Help.',
    'COMMUTE_NOT_TAKING_REQUESTS' => 'This trip is not taking new riders right now.',
    'COMMUTE_NOT_PAUSABLE' => 'This trip cannot be paused: it is not live, or a pause is already set.',
    'COMMUTE_LIVE' => 'This trip cannot be deleted while one of its drives is live. End that drive first.',
    'CAR_CHANGE_DROPS_RIDERS' => 'This car has fewer seats than riders booked on one of your days. Lower that day first.',
    'SWAP_TOO_LATE' => "It's too close to the ride to swap. You can swap from the next date.",
    'SWAP_RIDER_NOT_BOOKED' => "She isn't booked on that day.",
    'UNDO_EXPIRED' => 'It is too late to undo this.',
    'IDEMPOTENCY_KEY_REUSED' => 'This request key was already used for a different request.',
    'COMMUTE_TRIP_IN_PROGRESS' => 'A trip on this commute is in progress. End it with Cancel Active Trip first.',
    'COMMUTE_ROUTE_UNAVAILABLE' => "We couldn't calculate the road between your start and end. Try again.",
    'COMMUTE_AC_NOT_AVAILABLE' => 'Your car is registered without AC.',
    'WOMEN_ONLY_NOT_ALLOWED' => 'Only a woman driver can make a commute Women-only.',
    'COMMUTE_ROUTE_INVALID' => 'Please check the route: the origin and destination must differ, and pickup points must be along the way.',
    'COMMUTE_ARRIVAL_REQUIRED' => 'Choose when you need to arrive on every day. We work out when you leave.',
    'COMMUTE_SEATS_CONFLICT' => 'You already have more passengers booked than that number of seats.',
    'COMMUTE_VEHICLE_UNAVAILABLE' => 'That vehicle is not approved and active, so it cannot be used for a commute.',
    'COMMUTE_SEATS_EXCEED_APPROVED' => 'That is more seats than were approved on your car.',
    'VEHICLE_SEATS_NOT_APPROVED' => 'Your car has not been reviewed yet, so it has no approved seats. You can publish once the review is done.',

    // Seat requests and bookings.
    'SEAT_UNAVAILABLE' => 'The seats on that day have just been taken.',
    'PAYMENT_TYPE_NOT_AVAILABLE' => 'Only cash is available for now. Choose cash to send your request.',
    // Somebody was quicker. Not a fault of hers, and the wording should not imply one.
    'SEAT_OFFER_CLOSED' => 'That seat has already gone to someone else.',
    'BOOKING_RULES_NOT_AGREED' => 'Please agree to the group rules before requesting a seat.',
    'BOOKING_ALREADY_REQUESTED' => 'You already have a request open for this commute.',
    'BOOKING_ALREADY_BOOKED' => 'You already have a seat on that day.',
    'BOOKING_DEADLINE_PASSED' => 'Bookings for that day have closed.',
    'SEAT_REQUEST_NOT_PENDING' => 'That request has already been answered.',
    'SEAT_REQUEST_NOT_WAITLISTED' => 'That request is not on a waiting list.',
    'CALL_NOT_AVAILABLE' => 'A phone number is not available for this booking right now.',
    'BOOKING_WAITLIST_FULL' => 'The waiting list for this commute is full.',
    'BOOKING_NOT_CANCELLABLE' => 'That booking can no longer be cancelled.',
    'BOOKING_NOT_ENDED' => 'That journey has not ended yet.',
    'DEMAND_EXISTS' => 'You already have this demand.',
    'BOOKING_OWN_COMMUTE' => 'You cannot book a seat on your own commute.',
    'SEAT_REQUEST_WOMEN_ONLY' => 'This commute is for women only.',
    'COMMUTE_DEMAND_NOT_EDITABLE' => 'This saved commute has ended. Save a new one instead.',
    'BOOKING_RECURRING_DAYS_NOT_OFFERED' => 'This commute does not run on all of the days you asked for.',

    // Custom pickup points.
    'CHANGE_PROPOSAL_ALREADY_OPEN' => 'You already have a change waiting on your passengers. Edit that one instead of sending another.',
    'CHANGE_PROPOSAL_NOT_LIVE' => 'This proposal has already been settled.',
    'COMMUTE_SCHEDULE_LOCKED' => 'This day is too close to departure to change. Your passengers have already planned around it.',
    'BOOKING_BREAKS_FROZEN_PROMISE' => 'Adding this seat would make the commute arrive later than the passengers on board were promised.',
    'BOOKING_MOVES_FROZEN_PICKUP' => 'Adding this seat would move a passenger already on board to a pickup time more than 5 minutes from the one she was given.',
    'SEAT_REQUEST_POINTS_SAME' => 'Your pickup and drop-off are the same place. Choose two different points.',
    'SEAT_REQUEST_POINTS_OUT_OF_ORDER' => 'This commute reaches your drop-off before your pickup. Check which way round they are.',
    'SEAT_REQUEST_SUGGESTION_UNKNOWN' => 'That meeting point is not one this commute offers. Pick another, or choose a point on the map.',
    'PICKUP_DETOUR_TOO_LONG' => 'That pickup point is further off the driver’s route than they accept.',
    'PICKUP_ALREADY_REQUESTED' => 'You already have a pickup point waiting for an answer.',
    'PICKUP_REQUEST_NOT_PENDING' => 'That pickup request has already been answered.',
    'PICKUP_NOT_ON_COMMUTE' => 'That pickup point does not belong to this commute.',

    // Groups.
    'GROUP_NOT_ACTIVE' => 'This group is not active at the moment.',
    'GROUP_NOTICE_ALREADY_GIVEN' => 'You have already given notice to leave this group.',
    'GROUP_DRIVER_CANNOT_LEAVE' => 'A driver cannot leave their own group. Pause or archive the commute instead.',
    'GROUP_ABSENCE_OVERLAPS' => 'You already have an absence recorded over those dates.',
    'GROUP_ABSENCE_TOO_LONG' => 'That absence is longer than a planned absence can be.',

    /*
     * The trip lifecycle. Each of these is read by a driver standing beside her car at
     * seven in the morning, so each says what happened and what to do — never the name
     * of the state that refused.
     */
    'TRIP_ALREADY_STARTED' => 'This run has already started.',
    'TRIP_NOT_STARTED' => 'This run has not started yet.',
    'TRIP_INVALID_TRANSITION' => 'That step is not possible from where this run is now.',
    'TRIP_NOT_CANCELLABLE' => 'This run can no longer be cancelled.',
    'TRIP_DAY_TAKEN' => 'Another run of this commute is underway on that day.',
    'TRIP_TOO_EARLY_TO_START' => 'It is too early to start this run. Start it closer to the departure time.',
    'NO_SHOW_TOO_EARLY' => 'It is too early to mark a no-show. Wait until the 5-minute grace ends.',
    'NO_ARRIVAL_MARKED' => 'Mark your arrival at the pickup before marking a no-show.',
    'ATTENDANCE_NOT_CONFIRMABLE' => 'This passenger cannot be confirmed right now.',
    'ATTENDANCE_DISPUTE_WINDOW_CLOSED' => 'The window to dispute this trip has closed. Please contact support.',
    'ATTENDANCE_NOT_DISPUTABLE' => 'There is nothing to dispute on this trip.',
    'ATTENDANCE_ALREADY_DISPUTED' => 'You have already disputed this trip. We will let you know the decision.',
    'ATTENDANCE_DISPUTE_NOT_OPEN' => 'There is no open dispute on this trip.',
    'WAIT_TIMER_ALREADY_RUNNING' => 'A wait timer is already running for this passenger.',
    'WAIT_TIMER_NOT_RUNNING' => 'There is no wait timer running for this passenger.',
    'NOT_AT_PICKUP' => "You're not at this passenger's pickup point yet. Get closer and tap again.",
    'NO_RECENT_LOCATION' => "We couldn't get your location. Open YuGo and tap I've arrived again.",

    /*
     * Ratings. Double-blind, so the wording must not hint at whether the other person has
     * rated — "already closed" says the same thing however the other side behaved.
     */
    'RATING_WINDOW_CLOSED' => 'The time to rate this trip has passed.',
    'RATING_ALREADY_SUBMITTED' => 'You have already rated this trip.',
    'RATING_NOT_EDITABLE' => 'This rating can no longer be changed.',
    'TRIP_NOT_RATEABLE' => 'This trip cannot be rated.',
    'REVIEW_ALREADY_REPORTED' => 'You have already reported this review.',

    /*
     * Safety. Each of these is read by somebody who may be in a bad situation, so each says
     * what happened and what to do — no jargon, no state names.
     */
    'SOS_ALREADY_RESOLVED' => 'This emergency has already been dealt with.',
    'EMERGENCY_CONTACT_LIMIT_REACHED' => 'You have as many emergency contacts as we allow. Remove one to add another.',
    'EMERGENCY_CONTACT_DUPLICATE' => 'That number is already one of your emergency contacts.',
    'EMERGENCY_CONTACT_SELF' => 'That is your own number. Add somebody else you trust.',
    'CANNOT_BLOCK_SELF' => 'You cannot block yourself.',
    'ALREADY_BLOCKED' => 'You have already blocked this person.',
    'INCIDENT_NOT_REPORTABLE' => 'That trip cannot be reported.',
    'REPORT_WINDOW_CLOSED' => 'The time to report that trip has passed. Contact support if something serious happened.',
    'INCIDENT_EVIDENCE_LIMIT_REACHED' => 'You have attached as many files to this report as we allow.',
    'INCIDENT_CLOSED' => 'This report has been closed, so nothing more can be added to it. Please file a new report.',
    'LIVE_SHARE_ALREADY_ENDED' => 'That share link has already been stopped.',
    'NOTIFICATION_GROUP_LOCKED' => 'This group cannot be turned off.',
    'CHAT_NOT_OPEN' => 'Messages for this trip are not open right now.',
    'CHAT_CONTACT_INFO_NOT_ALLOWED' => 'Phone numbers and email addresses cannot be sent in trip chat. Keep the conversation here, where the platform can protect you both.',

    /*
     * Admin sign-in. One message for a wrong password and a wrong code, on purpose —
     * see ErrorCode::AdminCredentialsInvalid.
     */
    'ADMIN_CREDENTIALS_INVALID' => 'Those sign-in details are not correct.',
    'ADMIN_MFA_NOT_ENROLLED' => 'Finish setting up two-factor authentication before signing in.',
    'ADMIN_MFA_REQUIRED' => 'Enter the code from your authenticator app to continue.',

    // Read by an operator on the safety desk, not by a member.
    'SOS_ALREADY_ACKNOWLEDGED' => 'Another operator has already picked up this alert.',
    'SOS_NOT_ACKNOWLEDGED' => 'Pick up the alert before recording how it ended.',
    'INCIDENT_TRANSITION_NOT_ALLOWED' => 'This case has moved on since the page was loaded. Look at it again before acting.',
    'MEMBER_NOT_ACTIVE' => 'This account is not active — it may already be on hold. Reload before acting.',
    'MEMBER_NOT_SUSPENDED' => 'This account is not on hold any more. Reload before acting.',
    'BOOKING_NOT_RATEABLE' => 'This trip can no longer be rated.',
    'ESCORT_ALREADY_ARMED' => 'Escort mode is already on for this corridor.',
    'ESCORT_NOT_ACTIVE' => 'Escort mode is not running on this corridor any more. Reload before acting.',
    'PICKUP_UNREACHABLE' => 'The driver can no longer reach your pickup point on this journey.',

    // Debt and settlement.
    'RIDING_SUSPENDED_FOR_DEBT' => 'Booking is paused because a fee is still unpaid. Pay it from the Payments screen, or appeal, to book again.',
    'ACCOUNT_HAS_DEBT' => 'You cannot delete your account while you owe YuGo money. Pay it from the Payments screen first.',
    'ACCOUNT_HAS_TRIP_IN_FEE_WINDOW' => 'You have a trip coming up that would cost a fee to cancel. Once it is over you can delete your account.',
    'FEE_APPEAL_NOT_OPEN' => 'This appeal has already been decided.',
    'SUSPENSION_APPEAL_NOT_OPEN' => 'This appeal has already been decided.',
    'EARLY_DROP_NOT_ASKED' => 'There is no question to answer about this drop-off.',
    'DEBT_NOTHING_OWED' => 'You do not owe anything right now, so there is nothing to pay.',
    'DEBT_PAYMENT_NOT_PENDING' => 'This payment has already been confirmed or rejected.',
    'COUPON_NOT_ALLOWED' => 'A coupon needs a fee that was actually collected from the other person on the ride, and only one coupon per fee.',
    'APPEAL_NOT_PENDING' => 'This appeal has already been decided.',
    'REVIEW_REPORT_NOT_PENDING' => 'This report has already been reviewed.',
    'VEHICLE_IS_ACTIVE' => 'This is the car you drive now. Switch to another car before removing it.',
    'VEHICLE_IN_USE' => 'A commute still uses this car, so it cannot be removed.',

    // Testing API (staging only).
    'TEST_NUMBER_ONLY' => 'This testing call only works on a test phone number.',
    'OTP_NOT_REQUESTED' => 'No code is open for this number. Request one first.',
    'FAULT_LIMIT_REACHED' => 'You already have 10 open fault rules. Clear some first.',
    'TRIP_IN_PROGRESS' => 'A run with a real member aboard is under way, so it cannot be reset now.',
    'REQUEST_STILL_PENDING' => 'This request is still waiting for an answer, and moving it back that far would not end it.',
    'BOOKING_NOT_CANCELLED' => 'This booking is not cancelled, so it has no cancellation reason to change.',
    'DRIVER_NOT_APPROVED' => 'This account is not an approved driver yet.',
];
