<?php

namespace App\Domains\Notification\Enums;

use App\Domains\Notification\Support\Notifier;
use App\Domains\Trip\Support\DriverArrivalNotice;

/**
 * Everything the platform tells a member on its own initiative (Chapter 11).
 *
 * One case per message, each owning its category — and the category decides whether the
 * member may turn it off. Chapter 11: "Safety alerts (cannot be fully disabled)". An account
 * being put on hold is filed under safety for the same reason: a member must never miss being
 * told their access changed, whatever they switched off.
 *
 * The wording lives in `lang/{en,ar}/notifications.php` under the case's value; the client
 * routes on `type` and reads `data`, and shows `title`/`body` as written.
 */
enum NotificationType: string
{
    // ---- Safety (never fully off) -----------------------------------------
    case SosPickedUp = 'sos_picked_up';
    case ReportResolved = 'report_resolved';
    case ReportClosed = 'report_closed';
    case AccountOnHold = 'account_on_hold';
    case AccountReinstated = 'account_reinstated';

    // ---- Booking ------------------------------------------------------------
    case SeatRequested = 'seat_requested';

    /**
     * Somebody asked to join the driver's WAITING LIST (Feature 03 R-1, BOOK-18): her request
     * arrived on a day with no seat, or at a time she already rides with somebody else.
     *
     * Its own message rather than `seat_requested` with a flag, because the driver is being asked
     * a different question — "put her on your list?", not "give her a seat?" — and a lock screen
     * that said "would like to join your commute" would promise a seat nobody has. `data.kind`
     * is still `waitlist_application`, so an app routing on the request opens the same card.
     */
    case WaitlistApplicationReceived = 'waitlist_application_received';
    case SeatApproved = 'seat_approved';
    case SeatDeclined = 'seat_declined';

    case SeatRequestExpired = 'seat_request_expired';

    case RideRulesChanged = 'ride_rules_changed';

    case RiderAutoBooked = 'rider_auto_booked';

    case BookingMade = 'booking_made';

    case RemovedFromWaitlist = 'removed_from_waitlist';

    case SwapOfferTaken = 'swap_offer_taken';

    case SeatSwappedOut = 'seat_swapped_out';

    case RatingReceived = 'rating_received';

    case SeatCounterofferAnswered = 'seat_counteroffer_answered';
    case BookingCancelled = 'booking_cancelled';
    case TripDayCancelled = 'trip_day_cancelled';

    case TripDayCancelledByPlatform = 'trip_day_cancelled_by_platform';
    case MatchFound = 'match_found';

    /*
     * There is no `booking_vehicle_changed`. It existed while replacing a vehicle kept the
     * confirmed bookings and merely told each passenger the new plate; Feature 03 v5 cancels those
     * bookings instead, so nobody is left holding a seat to be told about. The two cases below
     * carry the news now.
     */

    // ---- Trip ---------------------------------------------------------------
    case TripStarted = 'trip_started';

    /**
     * Somebody got out of the driver's car before where she was going to set her down
     * (Feature 03 v5's passenger safety exit).
     *
     * 🔴 Filed under Trip and it reaches her mid-run, because she is driving and the car now has
     * one fewer person in it — she needs to know before she pulls up at a kerb for somebody who is
     * not there.
     *
     * 🔒 The body carries no reason. It may be about the driver, and it may be why the passenger
     * needed to get out; handing it to the person she left would make the exit something she had to
     * justify to them.
     */
    case PassengerEndedEarly = 'passenger_ended_early';

    /**
     * The driver stopped a journey that had set off, and this passenger had not been collected yet
     * (Feature 03 v5 §126's Cancel Active Trip).
     *
     * 🔴 The urgent one. She is probably standing somewhere waiting, and what she needs first is
     * "no car is coming" — a message that led with the cancellation of a booking would read, on a
     * lock screen, like paperwork about tomorrow.
     */
    case ActiveTripCancelled = 'active_trip_cancelled';

    /**
     * The same cancellation, reaching somebody who was in the car.
     *
     * 🔴 Separate from the one above although one act causes both, because she already knows the
     * journey stopped — she was there. What she does not know is whether she is stranded, so hers
     * says the ride she made still counts and points at what else runs from where she is.
     */
    case ActiveTripCancelledAboard = 'active_trip_cancelled_aboard';

    /**
     * A passenger gave up on the journey because the driver had not set off, or had driven past her
     * stop (Feature 03 v5 §241).
     *
     * 🔴 Separate from {@see self::PassengerEndedEarly} although both say "somebody is no longer
     * travelling with you", because they are opposite news to a driver. That one is about a
     * passenger's own decision inside a journey that is going fine. This one says **the driver's own
     * lateness just cost her a passenger** — and she may still be able to save the rest of the
     * morning if she is told plainly rather than discovering an empty seat.
     *
     * Unlike that one, the reason IS carried: it is a fact about her driving, not about the
     * passenger, and a driver told she lost somebody without being told why cannot act on it.
     */
    case PassengerExitedDriverDelay = 'passenger_exited_driver_delay';

    /**
     * Her commute was due to leave and has not (Feature 03 v5 §240's `+1m reminder`).
     *
     * To the DRIVER, one minute after departure. A minute is not an accusation — it is the most
     * useful moment to be reminded, because the commonest reason a run has not started is that she
     * is driving and has not tapped anything.
     */
    case CommuteNotStartedReminder = 'commute_not_started_reminder';

    /**
     * The driver has not set off (Feature 03 v5 §240's `+5m passenger warning`).
     *
     * 🔴 To each PASSENGER, and the earliest honest moment to say it. Five minutes of standing on a
     * kerb wondering is the thing this exists to end — she can decide to keep waiting, to ask in
     * the chat, or to make another arrangement, and all three need her to know.
     *
     * ⚠️ It does not tell her she may leave for free. That becomes true at departure, and it is on
     * her booking as `driverDelay` — a notification that announced an entitlement would be read as
     * advice to use it.
     */
    case CommuteNotStartedWarning = 'commute_not_started_warning';

    /**
     * The morning was never driven (Feature 03 v5 §240's `+20m auto-EXPIRED`, and the "Commute
     * expired" state in its home-screen list).
     *
     * To each passenger holding a seat. The day is written off, nothing is charged to her, and her
     * attendance is recorded as the driver not having come — so she needs to be told plainly rather
     * than discovering it from a journey that quietly stopped being upcoming.
     */
    case CommuteDayExpired = 'commute_day_expired';

    /**
     * She kept the car waiting and then boarded (Feature 03 v5 §239, §10).
     *
     * 🔴 **Delivered after her drop-off and never during the trip**, which v5 states outright. The
     * message would otherwise reach a woman sitting in the car beside the people she kept waiting,
     * with nowhere to go for the next forty minutes.
     *
     * Carries which warning it is and whether a fee has become possible, plus the id to dispute it
     * with — a warning somebody cannot answer is a punishment with no appeal.
     */
    case LateBoardingWarning = 'late_boarding_warning';

    /**
     * She did not travel: a recorded no-show, or a cancellation too close to departure for the seat
     * to be filled (Feature 03 v5 §239's second counter).
     *
     * Told as it is recorded — there is no journey to wait for, because she is not on it.
     */
    case MissedCommitmentWarning = 'missed_commitment_warning';

    // ---- Passenger fees (PAY-20 → PAY-22) — the rung past the warnings ------------
    // `:amount` in EGP, `:date` the day, `:hours` the appeal window. `data.warningId` is the appeal.

    /** A no-show with a fee on it (PAY-20). */
    case NoShowFee = 'no_show_fee';

    /** A lateness with a fee on it (PAY-22). Told after drop-off, like the warning. */
    case LateBoardingFee = 'late_boarding_fee';

    /** A late cancel: the fee that will be charged unless the seat is refilled (PAY-21). */
    case LateCancelFee = 'late_cancel_fee';

    /** The day departed and the seat stayed empty: the late-cancel fee is now charged. */
    case LateCancelFeeCharged = 'late_cancel_fee_charged';

    /** Somebody from the waiting list took the seat: the late-cancel fee is dropped (R-8). */
    case LateCancelFeeWaived = 'late_cancel_fee_waived';

    case NoShowDisputeDecided = 'no_show_dispute_decided';

    // ---- Driver fees (PAY-23 → PAY-29) — one message per act, the total of its seats ---------

    /** He cancelled seats — one passenger, a day, a pause, a delete, a new car, a block (PAY-23). */
    case DriverCancelFee = 'driver_cancel_fee';

    /** He ended a run that had set off (PAY-24, PAY-25). */
    case DriverEndedTripFee = 'driver_ended_trip_fee';

    /** He never came and the run expired (PAY-26). */
    case DriverNoShowFee = 'driver_no_show_fee';

    /** A passenger left or switched because he was late (PAY-29). */
    case DriverLateFee = 'driver_late_fee';

    /** "Did you ask to get off here?" — set down `:distance` km before her point (TRIP-20). */
    case EarlyDropCheck = 'early_drop_check';

    /**
     * Her appeal against a reliability event was approved (Feature 03 v5 §115).
     *
     * 🔒 The outcome only. The reviewer's note is written for the desk — it may name another
     * member, quote a driver, or record something about an investigation — so she is told what was
     * decided and support explains the rest.
     */
    case AppealApproved = 'appeal_approved';

    /** Her appeal was declined, and the event keeps counting. */
    case AppealDeclined = 'appeal_declined';

    case ChatMessage = 'chat_message';
    case RatingDue = 'rating_due';
    case RatingDueRiders = 'rating_due_riders';
    case RatingReminder = 'rating_reminder';

    /**
     * A seat she was waiting for came free and is being offered to her — and to everybody else on
     * the list at the same time (Feature 03 v3: first acceptance wins).
     *
     * 🔴 The wording must not promise her the seat. She is being told a race has started, and the
     * notification is the starting gun rather than the prize.
     */
    case SeatOffered = 'seat_offered';

    /**
     * Her confirmed seat was cancelled because the driver paused the whole commute, and she is back
     * on the waiting list (Feature 03 v5: "displaced passengers are notified and automatically
     * added to preserved waiting list").
     *
     * 🔴 The wording must not suggest the seat is waiting for her. v5: "Canceled seats never
     * auto-restore" — on resume the driver chooses who to offer a seat to, so being on the list is
     * a place in a queue and nothing more.
     */
    case CommutePausedSeatCancelled = 'commute_paused_seat_cancelled';

    /**
     * Her confirmed seats were cancelled because the driver deleted the commute (Feature 03 C-8,
     * COM-35). Every upcoming day goes, and unlike a pause she is NOT on a waiting list — there is
     * no commute left — so the wording points her to look for another one.
     */
    case CommuteDeletedSeatCancelled = 'commute_deleted_seat_cancelled';

    case CommutePausing = 'commute_pausing';

    case CommutePauseCancelled = 'commute_pause_cancelled';

    case CommuteResumedSeatBack = 'commute_resumed_seat_back';

    case VehicleChanging = 'vehicle_changing';

    /**
     * The driver picked her off the waiting list and offered her seats (Feature 03 v5's explicit
     * exception to the automatic fan-out, used when a commute resumes).
     *
     * 🔴 Separate from {@see self::SeatOffered} even though both announce an offer, because they
     * are different news. That one says a seat came free and a race has started. This one says a
     * particular driver chose HER, for a set of days — which is what a woman who lost her commute
     * to a pause has been waiting to hear. Collapsing them would make the second read like a
     * lottery ticket.
     *
     * It still promises nothing: the first acceptance committed by the server wins, as always.
     */
    case SeatsOfferedByDriver = 'seats_offered_by_driver';

    /**
     * The driver answered her request with a different pickup or drop-off, and it is her turn
     * (Feature 03 v5 §2).
     *
     * 🔴 Not a `SeatApproved` and not a `SeatDeclined`, and the wording must not read as either.
     * She has neither been given a seat nor refused one — she has been asked a question, and the
     * seat is still open while she answers it.
     */
    case PickupSuggested = 'pickup_suggested';

    case TimeChangeReceived = 'time_change_received';

    case TimeChangeReminder = 'time_change_reminder';

    case TimeChangeApplied = 'time_change_applied';

    case TimeChangeLeft = 'time_change_left';

    case TimeChangeAnswered = 'time_change_answered';

    case WaitlistTermsChanged = 'waitlist_terms_changed';

    /**
     * The same news, for the other reason it happens: the driver replaced her car, which starts a
     * fresh verification and cancels every future confirmed seat she had sold.
     *
     * Kept separate from the paused case rather than sharing one message with the reason
     * substituted in, because {@see Notifier} renders the wording
     * in the RECIPIENT's language — a reason phrase translated by the caller would arrive in the
     * caller's language inside the passenger's sentence.
     */
    case VehicleReplacedSeatCancelled = 'vehicle_replaced_seat_cancelled';

    // ---- Debt and weekly settlement (PAY-08 → PAY-19, PAY-34) ------------------
    // `:amount` is in EGP, written by `DebtNotices::egp()` — never piastres on a lock screen.

    /** Thursday: "EGP X due tomorrow" (PAY-11). */
    case DebtDueTomorrow = 'debt_due_tomorrow';

    /** Every day after a missed Friday, until it is paid (PAY-12). */
    case DebtOverdue = 'debt_overdue';

    /** The Friday passed: +10 % once, and no new commutes or riders until paid (PAY-12, PAY-13). */
    case DebtLateFeeAdded = 'debt_late_fee_added';

    /** The last reminder before the week-2 suspension (PAY-45). */
    case DebtSuspensionWarning = 'debt_suspension_warning';

    /** Staff saw the InstaPay transfer arrive and took it off the debt (PAY-09, ADM-03). */
    case DebtPaymentConfirmed = 'debt_payment_confirmed';

    /** Staff could not find the transfer; nothing came off the debt. */
    case DebtPaymentRejected = 'debt_payment_rejected';

    /** A coupon from RAFEEQ, for a ride where the other side was at fault (PAY-34). */
    case CouponIssued = 'coupon_issued';

    /**
     * Commission unpaid through a second Friday: suspended from DRIVING, every upcoming trip
     * cancelled (PAY-45). Filed under safety, like an account hold: a change to what she may do is
     * never something a member can switch off. She keeps Passenger mode.
     */
    case DrivingSuspendedForDebt = 'driving_suspended_for_debt';

    /**
     * A fee unpaid 14 days, or her debt over 200 EGP: riding suspended, every upcoming seat
     * cancelled, booking blocked until she pays (PAY-17, PAY-46). Safety, like the driver's.
     */
    case RidingSuspendedForDebt = 'riding_suspended_for_debt';
    /*
     * ---- The pushes Feature 03 files §8 found missing ----------------------------------------
     */

    /**
     * About an hour before the day's departure, to the driver and every confirmed passenger.
     *
     * One message for both sides, worded so it is true for both: the departure time is the day's,
     * and each of them has somewhere to be at it. Sent once, stamped on the day.
     */
    case TripStartsInHour = 'trip_starts_in_hour';

    /** The same, ten minutes out — the "put your shoes on" one. */
    case TripStartsSoon = 'trip_starts_soon';

    /**
     * The driver just finished the pickup before hers in route order — collected that passenger,
     * or recorded her as a no-show — so this passenger is next (Feature 03 files T-3).
     *
     * 🔴 Never to the first pickup: she is told the run started ({@see self::TripStarted}), and a
     * second message saying the same thing a second later is how notifications get ignored.
     */
    case DriverHeadingToYou = 'driver_heading_to_you';

    /**
     * The driver says she is at this passenger's meeting point, and the grace has started.
     *
     * Sent from one method, {@see DriverArrivalNotice}, when the driver's GPS-checked arrival at her
     * pickup starts her grace (TRIP-10).
     */
    case DriverArrived = 'driver_arrived';

    /**
     * The second "your driver has not set off" — at the +10 rung, after
     * {@see self::CommuteNotStartedWarning} at +5 (Feature 03 files §8: "late +5 / +10 min").
     *
     * Carries the number of minutes so the wording follows the setting rather than promising "10".
     */
    case CommuteStillNotStarted = 'commute_still_not_started';

    /*
     * The driver's five items, one notice per reviewer decision (F2-14, PROF-23). Filed under safety
     * with the account notices: whether she may drive is a change to her access, and that must reach
     * her whatever she switched off. `data.itemKey` is the key `GET /driver/verification` uses, so
     * the app opens that item. 🔒 Sent only to somebody who has started a driver application — a
     * passenger never hears about driver verification (PROF-12, E3).
     */
    case DriverItemApproved = 'driver_item_approved';

    // `data.rejectionReason` is the reviewer's words, so she replaces only that item (PROF-17).
    case DriverItemRejected = 'driver_item_rejected';

    /**
     * The whole verification became `verified`: she can publish. Once per account — replaces
     * `driver_documents_approved`, which said the same thing.
     */
    case DriverVerified = 'driver_verified';

    /**
     * Her driver application was sent back. 🔒 Without the reviewer's reason in the body — that is
     * on the application screen she is sent to; a lock screen is not the place for it.
     */
    case DriverDocumentsRejected = 'driver_documents_rejected';

    /**
     * An approved item with an expiry — her driving licence — is inside the warning window (PROF-15's
     * "Expiring"). Once per expiry date. `data.itemKey` + `data.expiresAt`. Replaces `licence_expiring`.
     */
    case DriverItemExpiring = 'driver_item_expiring';
    case DriverLicenceExpired = 'driver_licence_expired';
    case DriverSuspended = 'driver_suspended';

    /**
     * To the driver: RAFEEQ moved his departure for one day because a rider joined or left
     * (C-2, COM-15) — "Leave at 07:10 on 2026-11-03". Only on days where he gave an arrival time
     * and not a fixed departure, and never inside the schedule lock.
     */
    case DepartureTimeChanged = 'departure_time_changed';

    case PickupMovedEarlier = 'pickup_moved_earlier';

    case PickupTimeChanged = 'pickup_time_changed';

    case SeatApprovedPartly = 'seat_approved_partly';

    case VehicleRegistrationExpired = 'vehicle_registration_expired';

    case VehicleSuspended = 'vehicle_suspended';

    case VehicleReinstated = 'vehicle_reinstated';

    case CommuteArchived = 'commute_archived';

    case WaitlistedCommuteEnded = 'waitlisted_commute_ended';

    case PickupChangeRequested = 'pickup_change_requested';

    case PickupChangeApproved = 'pickup_change_approved';

    case PickupChangeAlternative = 'pickup_change_alternative';

    case PickupChangeRejected = 'pickup_change_rejected';

    case PickupChangeAlternativeAccepted = 'pickup_change_alternative_accepted';

    case PickupChangeAlternativeDeclined = 'pickup_change_alternative_declined';

    case PickupChangeExpired = 'pickup_change_expired';

    case PickupChangeExpiredForDriver = 'pickup_change_expired_for_driver';

    /** Staff to everyone, or to passengers or drivers (Z01). Inbox only, never a push (NOTIF-02). */
    case Announcement = 'announcement';

    /** Staff to one member, from their profile (D19). Inbox only. */
    case StaffMessage = 'staff_message';

    /**
     * A new app version is out (the dashboard's App versions page). Sent once per version, only to
     * members whose phone on that store is on an older version. Push and inbox; the data carries
     * `platform`, `version`, `storeUrl`, `minimumVersion` and `forceUpdate` so the app opens the
     * right store.
     */
    case AppUpdate = 'app_update';

    /** Staff answered in the member's support chat. Push and inbox; `data.conversationId`. */
    case SupportReply = 'support_reply';

    /**
     * A campaign from the dashboard's Campaigns page: title and body written by staff, push (when
     * the campaign says so) and inbox; `data.campaignId` and optionally `data.link`. Two types so
     * each obeys its own switch — service follows Trip, marketing follows Marketing (off by default).
     */
    case CampaignService = 'campaign_service';

    case CampaignMarketing = 'campaign_marketing';

    case LiveTripAutoShared = 'live_trip_auto_shared';

    case LiveTripAutoShareFailed = 'live_trip_auto_share_failed';

    case EveningCheck = 'evening_check';

    case LeaveNow = 'leave_now';

    case LeaveNowDriver = 'leave_now_driver';

    case DriveTomorrow = 'drive_tomorrow';

    case DriverRunningLate = 'driver_running_late';

    case RiderCantComeToday = 'rider_cant_come_today';

    case UnpaidReported = 'unpaid_reported';

    case UnpaidDisputeDecided = 'unpaid_dispute_decided';
    case SeatRequestSent = 'seat_request_sent';
    case SeatMoved = 'seat_moved';
    case TripLiveForYou = 'trip_live_for_you';
    case WayBackLiveForYou = 'way_back_live_for_you';
    case TripRidersNeedNearYou = 'trip_riders_need_near_you';
    case PaperRenewed = 'paper_renewed';

    public function category(): NotificationCategory
    {
        return match ($this) {
            self::SosPickedUp,
            self::ReportResolved,
            self::ReportClosed,
            self::AccountOnHold,
            self::AccountReinstated,
            self::DrivingSuspendedForDebt,
            self::RidingSuspendedForDebt,
            self::DriverItemApproved,
            self::DriverItemRejected,
            self::DriverVerified,
            self::DriverDocumentsRejected,
            self::DriverItemExpiring,
            self::DriverLicenceExpired,
            self::DriverSuspended,
            // About her account, from a person on the team: she cannot switch it off.
            self::StaffMessage,
            self::LiveTripAutoShared,
            self::LiveTripAutoShareFailed => NotificationCategory::Safety,

            self::DebtDueTomorrow,
            self::DebtOverdue,
            self::DebtLateFeeAdded,
            self::DebtSuspensionWarning,
            self::DebtPaymentConfirmed,
            self::DebtPaymentRejected,
            self::CouponIssued,
            self::UnpaidReported,
            self::UnpaidDisputeDecided => NotificationCategory::Payment,

            self::SeatRequestSent,
            self::SeatMoved,
            self::TripLiveForYou,
            self::WayBackLiveForYou,
            self::TripRidersNeedNearYou => NotificationCategory::Booking,

            self::PaperRenewed => NotificationCategory::Safety,

            self::SeatRequested,
            self::WaitlistApplicationReceived,
            self::SeatApproved,
            self::SeatDeclined,
            self::BookingCancelled,
            self::SeatOffered,
            self::CommutePausedSeatCancelled,
            self::CommuteDeletedSeatCancelled,
            self::CommutePausing,
            self::CommutePauseCancelled,
            self::CommuteResumedSeatBack,
            self::VehicleChanging,
            self::VehicleReplacedSeatCancelled,
            self::SeatsOfferedByDriver,
            self::PickupSuggested,
            self::SeatRequestExpired,
            self::RideRulesChanged,
            self::RiderAutoBooked,
            self::BookingMade,
            self::RemovedFromWaitlist,
            self::SwapOfferTaken,
            self::SeatSwappedOut,
            self::SeatCounterofferAnswered,
            self::TimeChangeReceived,
            self::TimeChangeReminder,
            self::TimeChangeApplied,
            self::TimeChangeLeft,
            self::TimeChangeAnswered,
            self::WaitlistTermsChanged,
            self::TripDayCancelled,
            self::TripDayCancelledByPlatform,
            self::DepartureTimeChanged,
            self::PickupMovedEarlier,
            self::PickupTimeChanged,
            self::SeatApprovedPartly,
            self::VehicleRegistrationExpired,
            self::VehicleSuspended,
            self::VehicleReinstated,
            self::CommuteArchived,
            self::WaitlistedCommuteEnded,
            self::PickupChangeRequested,
            self::PickupChangeApproved,
            self::PickupChangeAlternative,
            self::PickupChangeRejected,
            self::PickupChangeAlternativeAccepted,
            self::PickupChangeAlternativeDeclined,
            self::PickupChangeExpired,
            self::PickupChangeExpiredForDriver,
            self::MatchFound => NotificationCategory::Booking,

            self::TripStarted,
            self::PassengerEndedEarly,
            self::ActiveTripCancelled,
            self::ActiveTripCancelledAboard,
            self::PassengerExitedDriverDelay,
            self::CommuteNotStartedReminder,
            self::CommuteNotStartedWarning,
            self::CommuteDayExpired,
            self::LateBoardingWarning,
            self::MissedCommitmentWarning,
            self::NoShowFee,
            self::LateBoardingFee,
            self::LateCancelFee,
            self::LateCancelFeeCharged,
            self::LateCancelFeeWaived,
            self::NoShowDisputeDecided,
            self::DriverCancelFee,
            self::DriverEndedTripFee,
            self::DriverNoShowFee,
            self::DriverLateFee,
            self::EarlyDropCheck,
            self::AppealApproved,
            self::AppealDeclined,
            self::ChatMessage,
            self::RatingDue,
            self::RatingReceived,
            self::RatingDueRiders,
            self::RatingReminder,
            self::TripStartsInHour,
            self::TripStartsSoon,
            self::EveningCheck,
            self::LeaveNow,
            self::LeaveNowDriver,
            self::DriveTomorrow,
            self::DriverRunningLate,
            self::RiderCantComeToday,
            self::DriverHeadingToYou,
            self::DriverArrived,
            self::CommuteStillNotStarted,
            // Service news (road works, a new corridor). Follows her Trip switch.
            self::Announcement => NotificationCategory::Trip,
            // Like service news: an out-of-date app is what stops her trips working.
            self::AppUpdate => NotificationCategory::Trip,
            self::SupportReply => NotificationCategory::Safety,
            self::CampaignService => NotificationCategory::Trip,
            self::CampaignMarketing => NotificationCategory::Marketing,
        };
    }

    public function group(): NotificationGroup
    {
        return match ($this) {
            self::EveningCheck, self::DriveTomorrow => NotificationGroup::EveningBefore,

            self::PickupSuggested, self::SeatOffered, self::SeatApproved, self::SeatApprovedPartly, self::SeatDeclined,
            self::SeatRequestExpired, self::TimeChangeReceived, self::TimeChangeReminder, self::TimeChangeApplied,
            self::TimeChangeLeft, self::WaitlistTermsChanged, self::RemovedFromWaitlist, self::RideRulesChanged,
            self::SeatsOfferedByDriver, self::DepartureTimeChanged, self::PickupMovedEarlier, self::PickupTimeChanged,
            self::PickupChangeApproved, self::PickupChangeAlternative, self::PickupChangeRejected, self::PickupChangeExpired,
            self::WaitlistedCommuteEnded => NotificationGroup::DriverAnswers,

            self::LeaveNow, self::DriverRunningLate, self::TripStarted, self::DriverHeadingToYou, self::DriverArrived,
            self::TripStartsInHour, self::SeatSwappedOut, self::SeatMoved, self::CommuteDeletedSeatCancelled,
            self::CommutePausing, self::CommutePauseCancelled, self::CommuteResumedSeatBack, self::VehicleChanging,
            self::TripDayCancelled, self::TripDayCancelledByPlatform, self::BookingCancelled, self::ActiveTripCancelled,
            self::ActiveTripCancelledAboard, self::CommutePausedSeatCancelled, self::VehicleReplacedSeatCancelled,
            self::CommuteDayExpired, self::EarlyDropCheck, self::RatingDue, self::RatingReminder,
            self::CommuteArchived => NotificationGroup::RideDay,

            self::MatchFound, self::TripLiveForYou, self::WayBackLiveForYou => NotificationGroup::WatchedRoutes,

            self::ChatMessage, self::SupportReply, self::RatingReceived => NotificationGroup::Messages,

            self::UnpaidReported, self::UnpaidDisputeDecided, self::NoShowDisputeDecided, self::LateCancelFee,
            self::LateCancelFeeCharged, self::LateCancelFeeWaived, self::NoShowFee, self::LateBoardingFee,
            self::LateBoardingWarning, self::MissedCommitmentWarning, self::AppealApproved, self::AppealDeclined,
            self::CouponIssued, self::RidingSuspendedForDebt => NotificationGroup::FeesWarnings,

            self::CampaignService => NotificationGroup::Reminders,

            self::Announcement, self::AppUpdate, self::CampaignMarketing => NotificationGroup::News,

            self::SeatRequested, self::WaitlistApplicationReceived, self::RiderAutoBooked,
            self::PickupChangeRequested => NotificationGroup::NewRequests,

            self::SeatCounterofferAnswered, self::SwapOfferTaken, self::TimeChangeAnswered, self::PickupChangeAlternativeAccepted,
            self::PickupChangeAlternativeDeclined, self::PickupChangeExpiredForDriver => NotificationGroup::RidersAnswers,

            self::LeaveNowDriver, self::PassengerEndedEarly, self::PassengerExitedDriverDelay, self::RiderCantComeToday,
            self::BookingMade, self::CommuteNotStartedReminder, self::CommuteNotStartedWarning, self::CommuteStillNotStarted,
            self::TripStartsSoon, self::RatingDueRiders => NotificationGroup::DriveDay,

            self::DebtDueTomorrow, self::DebtOverdue, self::DebtLateFeeAdded, self::DebtSuspensionWarning,
            self::DebtPaymentConfirmed, self::DebtPaymentRejected, self::DrivingSuspendedForDebt, self::DriverCancelFee,
            self::DriverEndedTripFee, self::DriverNoShowFee, self::DriverLateFee => NotificationGroup::YugoFee,

            self::DriverItemExpiring, self::PaperRenewed, self::DriverLicenceExpired, self::VehicleRegistrationExpired,
            self::DriverItemApproved, self::DriverItemRejected, self::DriverVerified, self::DriverDocumentsRejected,
            self::VehicleSuspended, self::VehicleReinstated => NotificationGroup::Papers,

            self::SeatRequestSent, self::TripRidersNeedNearYou => NotificationGroup::InboxOnly,

            self::SosPickedUp, self::ReportResolved, self::ReportClosed, self::AccountOnHold, self::AccountReinstated,
            self::StaffMessage, self::LiveTripAutoShared, self::LiveTripAutoShareFailed,
            self::DriverSuspended => NotificationGroup::Safety,
        };
    }
}
