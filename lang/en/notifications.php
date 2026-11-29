<?php

/*
 * What the platform tells members on its own initiative (Chapter 11). Rendered in the
 * RECIPIENT's language at the moment of sending and stored as written, so the inbox reads the
 * same tomorrow even if this file changes.
 *
 * 🔒 Never a phone number, an address or a full name in these — a push body is shown on a lock
 * screen, to whoever is holding the phone.
 */
return [
    'sos_picked_up' => [
        'title' => 'Someone from YuGo is on it',
        'body' => 'A member of our safety team has picked up your alert.',
    ],
    'report_resolved' => [
        'title' => 'Your report has been dealt with',
        'body' => 'The safety team has dealt with your report. Open it to read what they did.',
    ],
    'report_closed' => [
        'title' => 'Your report has been closed',
        'body' => 'The safety team has closed your report. Open it to read their answer.',
    ],
    'account_on_hold' => [
        'title' => 'Your account is on hold',
        'body' => 'Your account is on hold while we review it, so new bookings are paused. Reference :case.',
    ],
    'account_reinstated' => [
        'title' => 'Your account is active again',
        'body' => 'Your account is active again. You can book as usual.',
    ],
    'seat_requested' => [
        'title' => 'New seat request',
        'body' => ':name would like to join your commute.',
    ],
    'waitlist_application_received' => [
        'title' => 'New waiting-list request',
        'body' => ':name would like to join your waiting list.',
    ],
    'seat_approved' => [
        'title' => 'You have a seat',
        'body' => ':name approved your seat request. Your seat is confirmed.',
    ],
    'seat_declined' => [
        'title' => 'Seat request not accepted',
        'body' => ':name could not take you on this commute. Search again for another.',
    ],
    'chat_message' => [
        'title' => 'New message from :name',
        'body' => ':name sent you a message. Open the trip to read it.',
    ],
    // Not a notification: the description of the report filed when a chat message is reported.
    'chat_report' => "Reported chat message.\nReason: :reason\nMessage: «:message»",
    'trip_day_cancelled' => [
        'title' => 'No ride on :date',
        'body' => ':name cancelled the commute for :date. Your other days are unchanged.',
    ],
    'trip_day_cancelled_by_platform' => [
        'title' => 'YuGo cancelled your ride on :date',
        'body' => 'Your :time ride on :date was cancelled by YuGo. You won\'t be charged. Find another commute for that day. Your other days are unchanged.',
    ],
    /*
     * 🔴 Leads with the fact she can act on. She is waiting somewhere, so "no car is coming" comes
     * before anything about a booking, and the second line is where to look rather than an apology.
     */
    'active_trip_cancelled' => [
        'title' => 'No car is coming',
        'body' => ':name had to stop the trip. Open it to see other commutes you can still catch.',
    ],
    'active_trip_cancelled_aboard' => [
        'title' => 'The trip was stopped',
        'body' => ':name stopped the trip. The part you rode still counts and you owe nothing. Open it to see what else runs from here.',
    ],
    'booking_cancelled' => [
        'title' => 'A seat was cancelled',
        'body' => ':name cancelled the booking for :date.',
    ],
    'passenger_removed_day' => [
        'title' => 'Removed from a day',
        'body' => ':name removed you from :date.',
    ],
    /*
     * 🔴 "First to accept gets it" is in the body on purpose. She is being told a race has started,
     * and a message that implied the seat was already hers would make losing it feel like it was
     * taken from her.
     */
    'seat_offered' => [
        'title' => 'A seat just opened up',
        'body' => 'A seat opened up on :name’s commute on :date. The first to accept gets it.',
    ],
    /*
     * 🔴 "You are back on the waiting list" rather than "your seat is being held". v5 is explicit
     * that cancelled seats never auto-restore and that the driver chooses who to offer a seat to on
     * resume, so a message implying the seat is kept for her would be a promise nobody made.
     *
     * The day count is in the body because one decision can take a whole week off a recurring
     * rider, and she is told once — a woman who loses five mornings should not have to count the
     * notifications to find out.
     */
    /*
     * 🔒 Passive, and deliberately so: a commute is also paused automatically when the driver's
     * licence lapses or her vehicle is suspended. "She paused it" would be false in those cases,
     * and naming the real cause would tell her passengers something about her documents that is
     * none of their business. "Has been paused" is true however it happened.
     */
    'commute_pausing' => [
        'title' => 'Your trip with :name is pausing',
        'body' => 'From :date :name is taking a break, so your rides from that day are cancelled. Your rides until then stay. Nothing is charged to you.',
    ],
    'commute_pause_cancelled' => [
        'title' => 'Your seat stays',
        'body' => 'Good news: :name is not pausing after all. Your seat stays as it was.',
    ],
    'commute_resumed_seat_back' => [
        'title' => 'Your seat is back',
        'body' => ':name is driving again. Your seat is offered back to you first from :date. Take it before others can.',
    ],
    'vehicle_changing' => [
        'title' => 'Your driver has a new car',
        'body' => ':name now drives a :colour :make :model. Your rides stay as they are; the plate shows on the ride day.',
    ],
    'commute_deleted_seat_cancelled' => [
        'title' => 'Your commute was cancelled',
        'body' => ':name has deleted this commute, so :days booked day(s) were cancelled. Search for another commute on your route.',
    ],
    'commute_paused_seat_cancelled' => [
        'title' => 'Your commute was paused',
        'body' => ':name’s commute has been paused, so :days booked day(s) were cancelled. You are back on the waiting list.',
    ],
    /*
     * 🔴 "Offered you a seat", not "gave you a seat". The driver chose who may race for these days;
     * the server still decides who wins, and she may be offered a day somebody else accepts first.
     */
    /*
     * 🔴 A question, not an answer. She has neither been given a seat nor refused one, and wording
     * that leaned either way would make her read the next screen expecting the wrong thing.
     */
    'time_change_received' => [
        'title' => 'Your trip’s times change from :date',
        'body' => 'From :date, keep riding with :name on the new times, or leave for free. No answer by your deadline counts as leaving.',
    ],
    'time_change_reminder' => [
        'title' => 'Answer the time change by tonight',
        'body' => 'Keep riding with :name on the new times, or leave for free. No answer counts as leaving.',
    ],
    'time_change_applied' => [
        'title' => 'Your new trip times start today',
        'body' => 'The change to your trip with :name is in effect. Check your next ride.',
    ],
    'time_change_applied_driver' => [
        'title' => 'Your new trip times start today',
        'body' => 'The change is in effect for every rider who kept her seat.',
    ],
    'time_change_left' => [
        'title' => 'You left the trip with :name',
        'body' => 'You didn’t answer :name’s time change, so you leave for free from :date. Nothing was charged and nothing is on your record.',
    ],
    'time_change_answered' => [
        'title' => ':name answered the time change',
        'body' => 'Open the change to see what :name chose.',
    ],
    'time_change_answered_keep' => [
        'title' => ':name keeps riding',
        'body' => ':name will ride on the new times.',
    ],
    'time_change_answered_leave' => [
        'title' => ':name is leaving',
        'body' => ':name won’t ride on the new times. Her seat frees up when the change starts.',
    ],
    'waitlist_terms_changed' => [
        'title' => 'A trip you’re waiting for changes',
        'body' => ':name changes this trip’s times or days from :date. You stay on the waiting list; seats offered later show the new times.',
    ],
    'pickup_time_changed' => [
        'title' => 'Your pickup time changed',
        'body' => 'Your pickup on :date is now at :time.',
    ],
    'seat_approved_partly' => [
        'title' => 'You have seats on :seated days',
        'body' => 'Confirmed on :seated days. There was no space on :days, so we added you to the waiting list for them. We\'ll tell you if a seat opens up.',
    ],
    'vehicle_registration_expired' => [
        'title' => 'Your car registration has expired',
        'body' => 'Your car registration has expired, so your commutes are paused and your bookings were cancelled. Upload the new registration, and you can resume once we approve it.',
    ],
    'vehicle_suspended' => [
        'title' => 'Your car was suspended',
        'body' => 'Your car was suspended after we reviewed a report about it, so your commutes are paused. Contact support to find out what is needed.',
    ],
    'vehicle_reinstated' => [
        'title' => 'Your car is approved again',
        'body' => 'Your car is approved again, so you can resume your commutes now. Cancelled bookings do not come back automatically.',
    ],
    'pickup_moved_earlier' => [
        'title' => 'Your pickup is earlier now',
        'body' => 'Your pickup on :date is now at :time.',
    ],
    'commute_archived' => [
        'title' => 'Your commute has ended',
        'body' => 'Your commute :from → :to has ended and was archived. You can duplicate it and publish it again.',
    ],
    'waitlisted_commute_ended' => [
        'title' => 'A commute you were waiting for ended',
        'body' => 'The commute :from → :to you were on the waiting list for has ended.',
    ],
    'departure_time_changed' => [
        'title' => 'Your departure time changed',
        'body' => 'Riders changed on :date, so leave at :time to arrive on time.',
    ],
    'seats_offered_by_driver' => [
        'title' => 'A driver offered you a seat',
        'body' => ':name offered you a seat on :days day(s). Accept to confirm — the first to accept each day gets it.',
    ],
    'vehicle_replaced_seat_cancelled' => [
        'title' => 'Your driver changed car',
        'body' => ':name is switching to another car, which has to be verified again, so :days booked day(s) were cancelled. You are back on the waiting list.',
    ],
    'match_found' => [
        'title' => 'A commute that fits your request',
        'body' => 'A new commute matches the trip you saved. Take a look before the seats go.',
    ],
    'match_found_in_area' => [
        'title' => 'A commute in :area',
        'body' => 'A new commute runs in :area, near the trip you saved. Take a look before the seats go.',
    ],
    'match_found_return' => [
        'title' => 'A return commute that fits your request',
        'body' => 'A new return commute leaves at :time. Take a look before the seats go.',
    ],
    'match_found_return_in_area' => [
        'title' => 'A return commute in :area',
        'body' => 'A new return commute leaves :area at :time, near the trip you saved. Take a look before the seats go.',
    ],
    'rating_due' => [
        'title' => 'How was your commute today?',
        'body' => 'Rate your trip with :name. Neither of you sees the other’s rating until both have rated.',
    ],
    'rating_due_riders' => [
        'title' => 'How was your commute today?',
        'body' => 'Rate the riders on today’s commute. Nobody sees a rating until both sides have rated.',
    ],
    'rating_reminder' => [
        'title' => 'Last day to rate your trip',
        'body' => 'Ratings for your trip on :date close soon, so rate it today.',
    ],
    'trip_started' => [
        'title' => ':name has started today’s commute',
        'body' => ':name has started today’s commute. Open the trip to follow the car.',
    ],
    /*
     * 🔒 No reason, and no suggestion that she owes the driver one. It may be about the driver. The
     * message says what she needs to know to drive the rest of her run.
     */
    'passenger_ended_early' => [
        'title' => ':name has left the car',
        'body' => ':name ended her journey early. You do not need to stop for her drop-off.',
    ],
    /*
     * 🔴 Says plainly that her own lateness caused it, because that is the only version she can act
     * on — and because the alternative is a seat that empties with no explanation.
     */
    'passenger_exited_driver_delay' => [
        'title' => ':name is no longer riding today',
        'body' => ':name left because the commute had not set off. No charge to her; you do not need to stop for her.',
    ],
    /*
     * To the driver, a minute after departure. Worded as a reminder and not a warning: the
     * commonest reason a run has not started is that she is already driving and has not tapped it.
     */
    'commute_not_started_reminder' => [
        'title' => 'Your commute was due to leave',
        'body' => 'Your commute was due to leave at :time and has not been started. Tap Start Commute so your passengers can see you are on the way.',
    ],
    /*
     * 🔴 To the passenger. It says what is true and stops there — it does NOT tell her she may
     * leave for free, because a notification announcing an entitlement reads as advice to use it.
     */
    'commute_not_started_warning' => [
        'title' => 'Your driver has not set off yet',
        'body' => ':name’s commute was due to leave at :time and has not started yet.',
    ],
    'commute_day_expired' => [
        'title' => 'Today’s commute did not run',
        'body' => ':name’s commute of :date was never started, so your seat for today has ended. You have not been charged.',
    ],
    /*
     * 🔴 v5 §10 gives this message almost word for word, including the explanation and the dispute
     * invitation: "You boarded after the 5-minute grace on Sun 18 Oct. 1st and 2nd are warnings; a
     * 3rd may lead to a fee. Tap to review or dispute."
     *
     * The explanation is not padding. A bare "warning recorded" is a punishment somebody cannot
     * place, cannot judge the seriousness of, and does not know she may answer.
     */
    'late_boarding_warning' => [
        'title' => 'Late pickup recorded (warning :ordinal)',
        'body' => 'You boarded after the 5-minute grace on :date. This is warning :ordinal: the 1st and 2nd are warnings; a 3rd may lead to a fee. Tap to review or dispute.',
    ],
    'missed_commitment_warning' => [
        'title' => 'Missed commute recorded (warning :ordinal)',
        'body' => 'Your seat on :date was not used and was too late to be filled. This is warning :ordinal: the 1st is a warning; a 2nd may lead to a fee. Tap to review or dispute.',
    ],
    'no_show_fee' => [
        'title' => 'No-show fee: EGP :amount',
        'body' => 'You were recorded as not there on :date. EGP :amount is added to your next ride. Disagree? Appeal within :hours hours.',
    ],
    'late_boarding_fee' => [
        'title' => 'Late pickup fee: EGP :amount',
        'body' => 'You boarded after the 5-minute grace on :date. EGP :amount is added to your next ride. Disagree? Appeal within :hours hours.',
    ],
    'late_cancel_fee' => [
        'title' => 'Late cancellation: EGP :amount unless your seat is taken',
        'body' => 'You cancelled :date within 12 hours of departure, so EGP :amount is due unless somebody from the waiting list takes your seat. Appeal within :hours hours.',
    ],
    'late_cancel_fee_charged' => [
        'title' => 'Late cancellation fee: EGP :amount',
        'body' => 'Nobody took your seat on :date, so EGP :amount is added to your next ride. Disagree? Appeal within :hours hours.',
    ],
    'late_cancel_fee_waived' => [
        'title' => 'No fee for your cancellation',
        'body' => 'Somebody from the waiting list took your seat on :date, so your late cancellation costs nothing.',
    ],
    'no_show_dispute_decided' => [
        'title' => 'Your no-show dispute was decided',
        'body' => 'We reviewed your dispute about :date. Open the trip to read the decision.',
    ],
    'driver_cancel_fee' => [
        'title' => 'Cancellation fee: EGP :amount',
        'body' => 'Cancelling confirmed seats close to departure adds EGP :amount to this week’s commission. Had an emergency? Appeal with evidence within :hours hours.',
    ],
    'driver_ended_trip_fee' => [
        'title' => 'Trip ended early: EGP :amount',
        'body' => 'Ending a run that had set off adds EGP :amount to this week’s commission. Breakdown or accident? Appeal with evidence within :hours hours.',
    ],
    'driver_no_show_fee' => [
        'title' => 'Missed trip: EGP :amount',
        'body' => 'Your run never started, so EGP :amount is added to this week’s commission. Appeal with evidence within :hours hours.',
    ],
    'driver_late_fee' => [
        'title' => 'Late start: EGP :amount',
        'body' => 'A passenger left because you were late, so EGP :amount is added to this week’s commission. Appeal within :hours hours.',
    ],
    'early_drop_check' => [
        'title' => 'Did you ask to get off here?',
        'body' => 'You were set down :distance km before your drop-off. Tell us if you asked for it — if you did not, you pay nothing for this ride.',
    ],
    'appeal_approved' => [
        'title' => 'Your appeal was approved',
        'body' => 'The record from :date no longer counts towards your reliability. It stays visible so you can see it was cleared.',
    ],
    'appeal_declined' => [
        'title' => 'Your appeal was reviewed',
        'body' => 'After review, the record from :date still stands. Contact support if you would like to discuss it.',
    ],
    'debt_due_tomorrow' => [
        'title' => 'EGP :amount due tomorrow',
        'body' => 'Your commission of EGP :amount for this week is due by Friday 23:59. Pay with InstaPay from the Payments screen.',
    ],
    'debt_overdue' => [
        'title' => 'EGP :amount is overdue',
        'body' => 'Your commission of EGP :amount is overdue. Pay with InstaPay to publish commutes and accept new riders again. Your booked rides continue.',
    ],
    'debt_late_fee_added' => [
        'title' => 'Commission overdue: EGP :fee late fee added',
        'body' => 'A late fee of EGP :fee was added to your overdue commission, so you now owe EGP :amount. Until it is paid you cannot publish commutes or accept new riders.',
    ],
    'debt_suspension_warning' => [
        'title' => 'Pay EGP :amount by Friday to keep driving',
        'body' => 'Pay the EGP :amount you owe by Friday 23:59, or your upcoming trips will be cancelled and driving suspended.',
    ],
    'debt_payment_confirmed' => [
        'title' => 'Payment received',
        'body' => 'EGP :amount has been taken off what you owe. Thank you.',
    ],
    'debt_payment_rejected' => [
        'title' => 'We could not confirm your payment',
        'body' => 'We could not confirm your last payment. Open YuGo fee to see why and what is still owed.',
    ],
    'coupon_issued' => [
        'title' => 'You have a coupon',
        'body' => 'You have a coupon for EGP :amount off what you owe next, for a ride that did not go as it should.',
    ],
    'driving_suspended_for_debt' => [
        'title' => 'Driving suspended',
        'body' => 'Your driving is suspended because your commission was not paid by the second Friday, and your upcoming trips were cancelled. Pay EGP :amount to drive again. You can still ride as a passenger.',
    ],
    'riding_suspended_for_debt' => [
        'title' => 'Riding suspended',
        'body' => 'A fee has stayed unpaid, so your upcoming trips were cancelled and booking is paused. Pay EGP :amount to ride again, or appeal from the app.',
    ],

    /*
     * Feature 03 files §8 — the pushes that were missing (W6). Each deep-links through `data`.
     */
    'trip_starts_in_hour' => [
        'title' => 'Your commute leaves in about an hour',
        'body' => 'Your commute leaves at :time, in about an hour. Open the trip for the details.',
    ],
    'trip_starts_soon' => [
        'title' => 'Your commute leaves in :minutes minutes',
        'body' => 'Your commute leaves in :minutes minutes, at :time.',
    ],
    'driver_heading_to_you' => [
        'title' => ':name is on the way to you',
        'body' => ':name is on the way to you. You are the next pickup, so be ready at your meeting point.',
    ],
    'driver_arrived' => [
        'title' => ':name has arrived',
        'body' => ':name has arrived at your meeting point.',
    ],
    'commute_still_not_started' => [
        'title' => 'Your driver is :minutes minutes late',
        'body' => ':name is :minutes minutes late: the commute was due to leave at :time and still has not started.',
    ],
    'driver_verified' => [
        'title' => 'You are a verified driver',
        'body' => 'Your documents were approved. You can publish your commute now.',
    ],
    'driver_item_approved' => [
        'title' => ':item approved',
        'body' => 'Your :item was approved.',
    ],
    'driver_item_rejected' => [
        'title' => ':item needs a new upload',
        'body' => 'Your :item needs a new upload. Open the app to see why, and replace only this item.',
    ],
    // The names of the five items, as they read in the two notices above.
    'driver_items' => [
        'government_id' => 'National ID',
        'selfie' => 'Selfie',
        'driving_licence' => 'Driving licence',
        'vehicle_registration' => 'Car registration',
        'vehicle_details' => 'Car details',
    ],
    'driver_documents_rejected' => [
        'title' => 'Your documents need a change',
        'body' => 'Your driver documents need a change. Open the app to see what to fix and send them again.',
    ],
    'driver_item_expiring' => [
        'title' => ':item expires soon',
        'body' => 'Your :item expires on :date. Upload the renewed one to keep driving.',
    ],
    'driver_licence_expired' => [
        'title' => 'Your driving licence has expired',
        'body' => 'Your driving licence has expired, so your commutes are paused and upcoming trips are cancelled. Send your renewed licence for review to drive again.',
    ],
    'driver_suspended' => [
        'title' => 'Your driving is suspended',
        'body' => 'Your driving is suspended: your commutes are paused and upcoming trips are cancelled, with no fee. You can still ride as a passenger. Contact support.',
    ],
    'pickup_change_requested' => [
        'title' => ':name asks for a new pickup',
        'body' => ':name asks to be picked up somewhere else, :minutes min more for you. Open it to accept or decline.',
    ],
    'pickup_change_approved' => [
        'title' => ':name accepted your new pickup',
        'body' => 'From your next trip, :name picks you up at the new spot.',
    ],
    'pickup_change_alternative' => [
        'title' => ':name suggested another spot',
        'body' => ':name can pick you up at :place instead. Open it to accept or keep your pickup.',
    ],
    'pickup_change_rejected' => [
        'title' => ':name kept your pickup',
        'body' => ':name can\'t pick you up at the new spot. Your pickup stays the same.',
    ],
    'pickup_change_alternative_accepted' => [
        'title' => ':name accepted your spot',
        'body' => 'From the next trip, you pick :name up at :place.',
    ],
    'pickup_change_alternative_declined' => [
        'title' => ':name kept their pickup',
        'body' => ':name prefers their current pickup to :place. Nothing changes.',
    ],
    'pickup_change_expired' => [
        'title' => 'Your pickup stays the same',
        'body' => 'Your new pickup wasn\'t answered before the ride, so it expired. You can ask again for a later trip.',
    ],
    'pickup_change_expired_for_driver' => [
        'title' => ':name\'s pickup request expired',
        'body' => 'You didn\'t answer :name\'s new pickup before the ride, so her pickup stays the same.',
    ],
    // Written by staff: the text is theirs, already in her language.
    'announcement' => [
        'title' => ':title',
        'body' => ':body',
    ],
    'campaign_service' => [
        'title' => ':title',
        'body' => ':body',
    ],
    'campaign_marketing' => [
        'title' => ':title',
        'body' => ':body',
    ],
    'support_reply' => [
        'title' => 'YuGo support replied',
        'body' => ':name from YuGo support replied to your message.',
    ],
    'app_update' => [
        'title' => 'YuGo :version is out',
        'body' => 'Update to version :version for the latest fixes and features.',
    ],
    'staff_message' => [
        'title' => ':title',
        'body' => ':body',
    ],
    'live_trip_auto_shared' => [
        'title' => 'Your trip was shared',
        'body' => 'Your live trip link went to :count trusted contact(s).',
    ],
    'live_trip_auto_share_failed' => [
        'title' => 'Your trip wasn’t shared',
        'body' => 'We couldn’t send your live trip link. Share it from the trip if you need to.',
    ],
    'pickup_suggested' => [
        'title' => ':name suggested a different pickup',
        'body' => ':name can take you from another pickup. Open the request to see it and answer.',
    ],
    'seat_request_expired' => [
        'title' => ':name didn’t answer in time',
        'body' => ':name didn’t answer your request in time, so it ended. Nothing was booked or charged.',
    ],
    'ride_rules_changed' => [
        'title' => ':name changed the ride rules',
        'body' => 'The ride rules on your trip with :name changed. Open the trip to see them.',
    ],
    'rider_auto_booked' => [
        'title' => ':name is booked',
        'body' => ':name fitted your trip and was booked at once.',
    ],
    'booking_made' => [
        'title' => ':name booked a seat',
        'body' => ':name took a seat on your trip.',
    ],
    'removed_from_waitlist' => [
        'title' => 'You left :name’s waiting list',
        'body' => ':name took you off the waiting list. Other rides are waiting for you in search.',
    ],
    'swap_offer_taken' => [
        'title' => ':name took the seat',
        'body' => ':name took the seat you offered her.',
    ],
    'seat_swapped_out' => [
        'title' => 'Your seat with :name ends',
        'body' => ':name gave your seat to another rider from :date. Nothing was charged and nothing is on your record.',
    ],
    'rating_received' => [
        'title' => 'You got a new rating',
        'body' => 'A rider rated your trip. Open your ratings to see it.',
    ],
    'seat_counteroffer_answered_accepted' => [
        'title' => ':name took your suggested pickup',
        'body' => ':name is booked from :stop.',
    ],
    'seat_counteroffer_answered_kept' => [
        'title' => ':name kept her pickup',
        'body' => ':name is booked from :stop, as you allowed.',
    ],
    'seat_counteroffer_answered_declined' => [
        'title' => ':name said no to the new pickup',
        'body' => ':name didn’t take the pickup you suggested, so the request ended.',
    ],
    'seat_counteroffer_answered' => [
        'title' => ':name answered your suggestion',
        'body' => 'Open the request to see the pickup :name chose.',
    ],
    'evening_check' => [
        'title' => 'Riding with :name tomorrow at :time?',
        'body' => 'Riding with :name tomorrow at :time? Skipping now is free until :freeUntil.',
    ],
    'evening_check_late' => [
        'title' => 'Riding with :name tomorrow at :time?',
        'body' => 'Riding with :name tomorrow at :time? Skipping now counts as a late cancel.',
    ],
    'leave_now' => [
        'title' => 'Leave now for :stop',
        'body' => 'Leave now for :stop · :walk min walk · :name arrives at :time. :car.',
    ],
    'leave_now_driver' => [
        'title' => 'Leave in :minutes min · start :time',
        'body' => 'Leave in :minutes min, start :time. :riders',
    ],
    'drive_tomorrow' => [
        'title' => 'Tomorrow · :coming of :total riders are coming',
        'body' => ':coming of :total riders coming · :date · leave :time · collect EGP :collect in cash. :away away, :noAnswer not answered yet.',
    ],
    'driver_running_late' => [
        'title' => ':name is running :minutes min late',
        'body' => ':name is running :minutes min late. New pickup time :time. You can cancel today for free.',
    ],
    'rider_cant_come_today' => [
        'title' => ':name can’t come today',
        'body' => ':name can’t come today. Her stop is off today’s plan and her seat is off what you collect.',
    ],
    'unpaid_reported' => [
        'title' => ':name says you didn’t pay',
        'body' => 'EGP :amount for your :date ride is added to your next ride with :name. Tap “I paid” if you did.',
    ],
    'unpaid_dispute_decided' => [
        'title' => 'We checked your unpaid ride',
        'body' => 'The EGP :amount stays on your next ride with :name.',
    ],
    'unpaid_dispute_decided_overturned' => [
        'title' => 'We checked your unpaid ride',
        'body' => 'You paid. The EGP :amount is removed.',
    ],
    'seat_request_sent' => [
        'title' => 'Request sent to :name',
        'body' => 'Waiting for :name to answer.',
    ],
    'seat_moved' => [
        'title' => 'Your :from rides move to :to',
        'body' => 'Your :from seat with :name moves to :to. You can keep your :from instead.',
    ],
    'trip_live_for_you' => [
        'title' => 'A trip you asked for is live',
        'body' => 'A driver now drives your road. Ask for a seat.',
    ],
    'way_back_live_for_you' => [
        'title' => 'The way back is live',
        'body' => 'Your driver now drives the way back too. Ask for a seat.',
    ],
    'trip_riders_need_near_you' => [
        'title' => 'Riders need a trip near you',
        'body' => ':count riders want a trip you could drive.',
    ],
    'paper_renewed' => [
        'title' => 'Paper renewed',
        'body' => 'Your :paper is valid until :date.',
    ],
];
