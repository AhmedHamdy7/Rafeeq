<?php

/*
|--------------------------------------------------------------------------
| Rafeeq domain configuration
|--------------------------------------------------------------------------
|
| These are the SHIPPED DEFAULTS only. Almost everything here is overridable
| at runtime through `platform_settings` (binding standard #11: no magic
| number lives in code), read via the per-domain settings accessors —
| `Identity\Support\AuthSettings`, `Identity\Support\ProfileSettings`,
| `Identity\Support\ConsentRegistry`. Never read this file directly from an
| Action, a Request or a Resource: go through the accessor, so the admin
| dashboard can retune the platform without a deploy.
|
| The one exception is marked DEPLOY-ONLY below. Infrastructure wiring must
| not be reachable from a dashboard: a mistyped transport there would take
| authentication down for everyone, and unlike a policy number it cannot be
| validated by looking at it.
|
| Where a value bounds a database column, the column width is the real
| ceiling — raising the setting past it turns a validation error into a
| truncated write. Those ceilings are noted inline.
|
*/

return [

    /*
     * The legal documents in force right now. Bumping a version here is what
     * makes every account's consent stale, so the app can require a
     * re-acceptance — which is the entire point of storing a version
     * alongside each consent rather than a bare boolean.
     */
    'legal' => [
        'terms_version' => env('RAFEEQ_TERMS_VERSION', '1.0'),
        'privacy_version' => env('RAFEEQ_PRIVACY_VERSION', '1.0'),
    ],

    /*
    |--------------------------------------------------------------------------
    | API documentation
    |--------------------------------------------------------------------------
    */
    'docs' => [
        /*
         * 🔒 DEPLOY-ONLY. Whether `/docs/api` is open to anyone who knows the URL.
         *
         * Off by default, and that default is the honest one: the OpenAPI document is the complete
         * API surface — every endpoint, every field name, every error code — which is exactly what
         * the mobile team needs and exactly what somebody probing the platform would start by
         * collecting. It does not hand out data or bypass a single check; it hands out a map.
         *
         * On a staging instance with seeded fictional data that trade is clearly worth it, and it
         * is the alternative to emailing a JSON file after every change. On anything holding real
         * people's journeys it is not, so:
         *
         *   · it is ignored outright when APP_ENV=production (see AppServiceProvider)
         *   · turning it off again is one variable, with no deploy
         *
         * The generated document is also available without exposing anything: `composer openapi`
         * writes it to a file you can send them.
         */
        'public' => (bool) env('RAFEEQ_PUBLIC_API_DOCS', false),
    ],

    'verification' => [
        /*
         * How long before a licence expires the driver card starts warning her.
         *
         * A policy number, so it belongs here with a `platform_settings` override rather than as a
         * literal in the read model (standard #11). Feature 02 v3 says renewal deadlines are
         * configurable and explicitly "don't assume 30 days" — thirty is a starting point, not a
         * rule, and an operator can move it without a deploy.
         */
        'licence_expiry_warning_days' => 30,

        /*
         * DEPLOY-ONLY. Which filesystem disk holds identity documents.
         *
         * Decision D7: a private S3-compatible bucket, never a public URL.
         * The default `documents` disk is private local storage for
         * development; production sets this to `s3`. It is not runtime-tunable
         * because moving the disk out from under existing rows would orphan
         * every document already stored.
         */
        'documents_disk' => env('RAFEEQ_DOCUMENTS_DISK', 'documents'),

        /*
         * DEPLOY-ONLY. Whether a document link points straight at storage
         * (a presigned URL, decision D7) or at our own signed route.
         *
         * An explicit flag rather than asking the disk what it supports: that
         * capability is not stable. `Storage::fake()` makes EVERY disk claim it
         * can presign, so a capability check silently takes a different branch
         * under test than in production — which is the one place the difference
         * must not exist, because the two branches have different security
         * properties. Turn this on wherever `documents_disk` is S3.
         */
        'presigned_document_urls' => env('RAFEEQ_PRESIGNED_DOCUMENT_URLS', false),

        /*
         * How long an identity or vehicle document's file is kept after UPLOAD before
         * `files:purge-expired` destroys it (ERD §18). Decided 2026-10-06: 90 days from upload,
         * editable from Settings. Stamped onto each row as `purge_after` when the file arrives,
         * so a later change never extends the life of a file sent under the old policy.
         */
        'document_retention_days' => 90,

        /*
         * DEPLOY-ONLY. Which scanner inspects an upload before it can be
         * submitted for review. `signature` is the development scanner and
         * refuses to run in production, so shipping without a real engine
         * fails loudly instead of waving malware through.
         */
        'virus_scanner' => env('RAFEEQ_VIRUS_SCANNER', 'signature'),

        // How long a document access link stays valid. Short because the link
        // is the only thing standing between a leaked URL and someone's
        // national ID.
        'document_url_ttl_seconds' => 120,

        'max_document_size_kilobytes' => 8192,

        /*
         * 🔒 The largest PICTURE we will open, in megapixels — which is a different limit from the
         * one above and is the one that matters.
         *
         * A compressed image says nothing about what it costs to decode. A few hundred kilobytes
         * of JPEG can declare 20000 × 15000 pixels, and GD allocates four bytes per pixel — 1.2 GB
         * — before anything else gets a say. That is a decompression bomb, and it is reachable by
         * any signed-in account through the document and evidence endpoints. A byte limit does not
         * stop it, because the file really is small.
         *
         * 16 megapixels covers every mainstream phone camera (12 MP is typical) with room above
         * it, and bounds the decoded bitmap at about 64 MB, which fits inside a 128 MB process.
         * Raising this means raising `memory_limit` with it — see DEPLOYMENT.md.
         *
         * Clients should downscale before uploading anyway: nothing here needs more than 2400px on
         * its longest side, and the image is resized to that regardless.
         */
        'max_document_megapixels' => 16,

        // Attempts before a verification type is locked and needs an admin to
        // reopen it — an upload loop is the cheapest way to probe what a
        // reviewer accepts.
        'max_submission_attempts' => 5,

        /*
         * What the Verification Centre tells somebody to expect while they wait —
         * the screen's "Pending review · usually under 2 hours".
         *
         * ⚠️ A TARGET, not a guarantee, and nothing enforces it: no alert fires when the
         * queue runs past it. It is here rather than hard-coded because operations will
         * want to change it without a deploy the first busy week (standard #11), and a
         * number nobody can adjust becomes a lie instead of an estimate.
         *
         * Deriving it from how long the queue has actually been taking would be better,
         * and needs review timings the platform has not collected yet.
         */
        'expected_review_minutes' => 120,
    ],

    /*
     * DEPLOY-ONLY. `RAFEEQ_RATE_LIMITS=off` turns off the request limits (OTP, search, chat, reports)
     * for a test environment. Ignored on APP_ENV=production — see RateLimits.
     */
    'rate_limits_enabled' => env('RAFEEQ_RATE_LIMITS', 'on') !== 'off',

    'admin_mfa_enabled' => filter_var(env('RAFEEQ_ADMIN_MFA_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /*
     * The dashboard's maps (Google Maps JavaScript API). Off by default; also needs
     * `GOOGLE_MAPS_BROWSER_KEY` — see AdminMaps.
     */
    'admin_maps_enabled' => filter_var(env('RAFEEQ_ADMIN_MAPS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    /*
     * The debt-only ledger and the weekly settlement (PAY-08 → PAY-19, PAY-34, PAY-45, PAY-46;
     * decisions D-0004 → D-0007, D-0009, D-0017, D-0018). Every number here is an admin setting
     * (ADM-06) — see `DebtSettings`.
     *
     * Gone with this block: `payment.collection_delay_minutes` (a seat is PAID the moment she is
     * dropped off, PAY-07, not two hours later) and `payment.max_driver_debt_piastres` (there is no
     * cap on driver debt, PAY-15 / D-0006 — the weekly deadline replaced it).
     */
    /*
    |--------------------------------------------------------------------------
    | Fees (PAY-20 → PAY-29, PAY-47; Feature 03 backend file F-1 → F-13)
    |--------------------------------------------------------------------------
    |
    | Every percentage is of the seat price the booking froze (all its seats). Every fee goes to
    | RAFEEQ (PAY-33), lands on the ledger with its reason, is told to the person with the amount
    | and "appeal within 48h", and is credited back if the appeal wins (PAY-10).
    |
    | 🔴 Three passenger counters, kept apart (decision B4): no-show, late cancel, lateness. Each
    | counts back while events keep coming less than `counter_reset_days` apart; a gap that long
    | starts it again at the first rung.
    */
    'fees' => [
        'unpaid_dispute_answer_days' => 2,
        'counter_reset_days' => 90,

        // PAY-20, the no-show ladder: 1st a warning, then these.
        'no_show_step_2_percent' => 30,
        'no_show_step_3_percent' => 50,
        'no_show_step_4_percent' => 75,
        'no_show_step_5_percent' => 100,

        /*
         * PAY-21: a cancellation within this many hours of departure is a late cancel; earlier is
         * free. Its fee is this share of the no-show step at the same rung (a quarter: 7.5 %,
         * 12.5 %, 18.75 %, 25 %) — and nothing at all if the seat is refilled from the waiting list
         * before departure.
         */
        'late_cancel_hours' => 12,
        'free_cancel_pickup_moved_minutes' => 10,
        'late_cancel_share_percent' => 25,

        // PAY-22, the lateness ladder: 1st and 2nd warnings, then these.
        'lateness_step_3_percent' => 10,
        'lateness_step_4_percent' => 20,
        'lateness_step_5_percent' => 25,

        // SAFE-11: every appeal within this many hours of the fee or decision appearing.
        'appeal_hours' => 48,

        /*
         * PAY-23, the driver cancelling before the trip — one passenger, the day, a pause, a delete,
         * a vehicle replacement, a block — per affected confirmed seat, by the notice he gave:
         * `driver_cancel_free_hours` or more → nothing; down to `driver_cancel_short_hours` → the
         * mid fee; less → the short fee.
         */
        'driver_cancel_free_hours' => 16,
        'driver_cancel_short_hours' => 10,
        'driver_cancel_mid_percent' => 10,
        'driver_cancel_short_percent' => 25,
        'driver_delete_free_hours' => 24,
        'driver_delete_partial_percent' => 10,
        'driver_delete_late_hours' => 10,
        'driver_delete_late_percent' => 25,

        // PAY-24, PAY-25, PAY-28: ending a run that set off, or dropping her early without asking.
        'driver_active_cancel_percent' => 100,

        /*
         * PAY-24: after a breakdown, accident or emergency, a passenger who travelled more than this
         * share of her own route pays that share of the fare; at or below it, nothing.
         */
        'pro_rata_free_percent' => 25,

        // PAY-26: the driver never started and the run expired.
        'driver_no_show_percent' => 50,

        // PAY-29: per passenger who left or switched because he was late.
        'driver_late_percent' => 25,

        // TRIP-20: a drop-off this far before her agreed point, without her asking, is checked.
        'early_drop_meters' => 1000,

        // PAY-31, PAY-32: a lie about paying, once staff establish it, costs this share.
        'payment_lie_passenger_percent' => 150,
        'payment_lie_driver_percent' => 50,

        // PAY-47: a man confirmed to have booked a women-only commute owes this share of the seat.
        'women_only_misuse_percent' => 100,
    ],

    'attendance' => [
        'evening_check_hour' => 21,
        'driver_summary_hour' => 22,
    ],

    'debt' => [
        'unpaid_ride_settle_days' => 14,

        // Paying a week's commission after its Friday adds this much, once (PAY-13: 180 → 198).
        'late_fee_percent' => 10,

        /*
         * How many Friday deadlines a week's debt may miss before the driver is suspended from
         * driving (PAY-45: "still unpaid at the end of week 2"). The first missed Friday blocks
         * publishing and new riders (PAY-12); this one cancels everything.
         */
        'weeks_before_suspension' => 2,

        // A passenger's fee unpaid this many days without riding suspends her (PAY-17).
        'passenger_suspension_days' => 14,

        // …or her debt going OVER this (PAY-17: 200 EGP).
        'passenger_suspension_limit_piastres' => 20_000,

        // A coupon is this share of the fee actually collected from the other side (PAY-34).
        'coupon_percent' => 50,

        /*
         * The Cairo hour the day's debt reminder goes out — the Thursday "due tomorrow", the daily
         * "overdue" after Friday, and the warning before suspension (Feature 03 backend file §8).
         */
        'reminder_hour' => 18,
    ],

    'booking' => [
        'answered_list_days' => 30,
        'auto_book_offer_after' => 2,
        'auto_book_min_rating_tenths' => 45,
        'swap_offer_widen_hours_before' => 12,
        'swap_offer_wait_minutes' => 60,
        'late_request_cutoff_minutes' => 0,
        'late_request_window_minutes' => 120,
        'answer_deadline_evening_hour' => 20,
        'answer_deadline_hours' => 24,
        // Owner decision 18: inside the 12-hour lock a new rider may not move an existing pickup by more than this.
        'frozen_pickup_shift_seconds' => 300,

        /*
         * DEPLOY-ONLY. Whether a seat may be requested with `paymentType: online` (P-4, PAY-01).
         * The beta is cash only: there is no payment provider, so an online booking would be a
         * promise of a collection nobody makes. Turned on in the release that ships a provider —
         * a code change anyway, which is why this is not an admin setting.
         */
        'online_payments_enabled' => false,

        /*
         * How long a request to join a run that is ALREADY MOVING waits for an answer
         * (Feature 03 v5 §416: *"3-minute expiry ... the 3-minute active-ride request is the only
         * timed item left"*).
         *
         * 🔴 v5's number, and the only countdown left in the product — every other timer was
         * deliberately removed. Three minutes because the question itself is perishable: a woman
         * asking to be picked up by a car that is two streets away is asking about where it is
         * now, and an answer ten minutes later is an answer to a different question.
         */
        'during_ride_request_expiry_minutes' => 3,

        'max_waitlist_size' => 0,

        /*
         * Cancellation fees are NOT implemented: the policy is open question #7
         * in MASTER_PLAN §19, deferred to Phase 8, and the chapter itself is
         * explicit that Chapter 7 is "very general" on it.
         *
         * Until it exists, cancelling releases the seat and charges nothing. A
         * guessed fee would be money taken from a real person on the strength of
         * an assumption, which is the one kind of guess that must not ship.
         */
        'cancellation_fee_piastres' => 0,

        /*
         * How far ahead a recurring membership is seated.
         *
         * Bound to the same horizon as trip generation on purpose: bookings can
         * only be made for days that exist, and generation only creates 30 days
         * at a time. A larger number here would silently seat fewer days than it
         * promised; a smaller one would leave a committed member unseated on days
         * that were already generated.
         */
        'recurring_horizon_days' => 30,
    ],

    'home' => [
        'ended_journey_fresh_hours' => (int) env('RAFEEQ_HOME_ENDED_FRESH_HOURS', 24),
        'etag_timezone' => 'Africa/Cairo',
        'etag_max_age_seconds' => (int) env('RAFEEQ_HOME_ETAG_MAX_AGE_SECONDS', 300),
        'etag_live_seconds' => (int) env('RAFEEQ_HOME_ETAG_LIVE_SECONDS', 30),
    ],

    'ui' => [
        'undo_seconds' => 10,
    ],

    'undo' => [
        'keep_hours' => 1,
    ],

    'idempotency' => [
        'keep_hours' => 24,
    ],

    'api' => [
        /*
         * Paging for every list that grows with use.
         *
         * A default is not an optimisation, it is a correctness rule: an unbounded list
         * endpoint answers a driver's second year with every booking they have ever had,
         * in one response, and the first time that happens is in production on a phone.
         *
         * The ceiling matters as much as the default — `perPage` comes from the client,
         * so without one a caller can ask for a million rows and the limit is only
         * advisory.
         */
        'default_per_page' => 20,
        'max_per_page' => 100,
    ],

    'admin' => [
        /*
         * How many 30-second TOTP steps either side of now are accepted.
         *
         * 1 means a code stays valid for about 90 seconds, which covers a phone clock
         * drifting and somebody typing slowly. Larger values widen the window in which
         * a captured code is still usable — and the replay guard
         * (`admin_users.mfa_last_used_timestamp`) only stops the SAME code being reused,
         * not a different code from a wider window.
         */
        'mfa_window' => 1,

        /*
         * Chapter 12 §Security: "session timeout". Much shorter than a member's
         * session, because an unattended admin browser is a far worse thing to leave
         * open than an unattended passenger app — it can approve drivers and read
         * identity documents.
         */
        'session_idle_minutes' => 30,

        /*
         * How soon the platform promises to look again at an account it put on hold
         * (screen 35: "Expected update — within 24h").
         *
         * Written onto the suspension when it is created, so a member told 24 hours is held
         * to 24 hours even if this is later changed. Overdue holds are flagged on the
         * MEMBERS page — an account frozen and then forgotten is the failure this exists to
         * make visible.
         */
        'suspension_review_hours' => 24,

        /*
         * AUTH-19 (follow-up F1-3): a suspended member appeals within this many hours of the
         * hold, and a second time — with new evidence — within this many hours of the first
         * appeal being turned down. The same 48 hours as every other appeal in the product.
         */
        'suspension_appeal_hours' => 48,
    ],

    'group' => [
        /*
         * The longest planned absence. Beyond this it is not an absence, it is
         * leaving — and calling it an absence would keep a seat nominally held by
         * someone who is not coming back this term.
         */
        // One month (R-7, BOOK-32); longer than that is a pause with no end date.
        'max_absence_days' => 31,
    ],

    'matching' => [
        /*
         * How long a cached result set stays usable. An hour because seats move:
         * longer, and the cache starts offering days that have filled up.
         */
        'score_cache_minutes' => 60,

        /*
         * How long a saved demand keeps looking for a match. A request nobody
         * matched for two months is no longer what that person wants, and
         * notifying them then would be worse than silence.
         */
        'demand_expiry_days' => 60,

        /*
         * What a search or a demand uses when the app does not send `maxWalkMinutes` /
         * `maxDetourMinutes`: the design never asks for either.
         */
        'demand_default_walk_minutes' => 10,
        'demand_default_detour_minutes' => 15,

        /*
         * A demand whose origin and destination are closer than this is refused: it can never
         * match anything.
         */
        'demand_min_trip_metres' => 300,

        /*
         * The score a newly published commute must reach before its match is
         * worth interrupting someone for. A notification about a poor match
         * teaches people to ignore notifications.
         */
        'notification_score_threshold' => 60,

        /*
         * At most one match notification per demand per day, however many
         * commutes are published. Anti-spam is the point: a passenger who saved
         * one request should not be woken by a burst.
         */
        'notification_cooldown_hours' => 24,

        // Chapter 5: "search requests rate limited".
        'searches_per_user_per_minute' => 20,

        /*
         * How many Recent Searches are kept and shown (Feature 03 v5 §3).
         *
         * 🔒 A bound rather than a growing log, and the reason is privacy rather than storage. "We
         * keep your last twenty searches" is a sentence that can be said out loud; the same data
         * described honestly as "ninety days of everywhere you looked" is something nobody would
         * agree to. Twenty is also more than a search box can show.
         */
        'recent_searches_kept' => 20,

        /*
         * "Find another commute", for a journey that was taken away from her (Feature 03 v5 §126,
         * §441). She is not filling a search form in — the server answers from her booking — so
         * these are the figures it answers WITH, and they are deliberately more generous than the
         * ones she would pick herself.
         *
         * A woman at a roadside whose ride just stopped will walk further and accept a longer way
         * round than the same woman planning next month's commute on her sofa, and a list filtered
         * to her sofa preferences would be empty exactly when she needs it. They are ceilings, not
         * targets: results are still ranked, so a nearer one still comes first.
         */
        'alternatives' => [
            'max_walk_minutes' => 20,
            'max_detour_minutes' => 20,

            /*
             * How far ahead of now still counts as "soon". Three hours rather than the rest of the
             * day: past that it is not a replacement for this morning, and the ordinary search is
             * the better tool for planning another day.
             */
            'window_minutes' => 180,
        ],
    ],

    'commute' => [
        'suggest_max_walk_minutes' => 10,
        'change_notice_days' => 7,
        'change_reminder_hours' => 24,
        /*
         * 🔴 The matching limits (COM-31, decision C8 of 2026-10-31). These used to be the driver's
         * own `maxDetourMinutes` / `maxWalkMinutes` per commute; they are now the platform's, and
         * only an admin moves them (ADM-06). A driver who could choose a thirty-minute detour was
         * choosing to make his first passenger late for work.
         *
         * - `max_pickup_points` / `max_dropoff_points`: the most distinct stops of each kind one
         *   commute takes — the driver's suggested points when he draws the route, and the riders'
         *   own points on any one day. Chapter 4 said 4 + 2; the partners decided 3 + 3.
         * - `match_radius_meters`: how far a passenger's pickup or drop-off may sit from the
         *   driver's route.
         * - The detour tiers (COM-40): a passenger's point within `match_radius_meters`, up to
         *   `on_way_request_minutes` for her and `on_way_trip_minutes` for the whole trip is on the
         *   way; within `far_radius_meters`, `far_request_minutes` and `far_trip_minutes` is a bit far.
         *   Beyond that a request can't be sent.
         */
        'max_pickup_points' => 3,
        'demand_corridor_meters' => 1500,
        'own_stops_max_added_minutes' => 10,
        'own_stops_max_added_meters' => 5000,
        'max_dropoff_points' => 3,
        'match_radius_meters' => 1500,
        'far_radius_meters' => 3000,
        'on_way_request_minutes' => 10,
        'far_request_minutes' => 15,
        'on_way_trip_minutes' => 20,
        'far_trip_minutes' => 30,

        /*
         * 🔴 How many hours before departure a day's arrangements freeze (Feature 03 v5).
         *
         * A policy number, not a technical one (standard #11): sixteen hours is a choice about how
         * much notice a woman needs to rearrange her morning, and it may move.
         *
         * ⚠️ Note what it does and does not cover. A published commute's route and schedule are
         * already unchangeable in this codebase — `CommuteState::assertEditable()` allows those
         * only on a DRAFT — so this is not what freezes them. It governs the pickup schedule, which
         * an approved pickup-point change can still move, and it is the window inside which a new
         * booking has to be compatible with the arrival the riders on board were promised. See
         * {@see \App\Domains\Commute\Support\ScheduleLock}.
         */
        'schedule_lock_hours' => 12,

        'min_gap_between_commutes_minutes' => 10,

        'return_window_minutes' => 30,

        /*
         * How far ahead scheduled trips are generated. NOT to the schedule's
         * end date: 5,000 offers × ~110 workdays would be 550,000 rows on day
         * one, in the fastest-growing table in the system. A daily job rolls
         * the horizon forward instead.
         */
        'generation_horizon_days' => 30,

        // Chapter 4 §4: "no infinite commutes" — an end date is mandatory, and
        // this bounds how far out it may be.
        'max_schedule_months' => 12,
    ],

    /*
     * The trip itself (Chapter 8, Phase 9).
     */
    'trip' => [
        /*
         * How long before departure a driver may press "start".
         *
         * 0 (owner, 2026-12-02): a drive starts at its departure time or any time after it, so
         * a driver with nobody booked may wait for requests and set off later. `phpunit.xml` keeps
         * 90 so the tests that start a run shortly before it leaves keep running.
         */
        'start_window_minutes' => (int) env('RAFEEQ_TRIP_START_WINDOW_MINUTES', 0),

        'driver_starting_soon_minutes' => 15,
        'leave_now_buffer_minutes' => 2,
        'wait_extend_seconds' => 120,
        'running_late_max_minutes' => 30,
        'dropoff_geofence_meters' => 150,
        'pickup_geofence_meters' => 150,
        'dropoff_dwell_seconds' => 30,
        'safe_stop_max_meters' => 1500,
        'live_activity_min_interval_seconds' => 15,
        'live_activity_min_eta_change_minutes' => 1,
        'open_dropoff_close_hours' => 2,

        /*
         * How long past the promised arrival a driver is left alone before the run is offered up
         * for closing, and how much longer "Still driving" buys her (Feature 03 v5: "+15m past
         * promised arrival show still-driving/finish, +5m auto-finish ... Still Driving extends
         * next check by 15m").
         *
         * 🔴 A run is only ever closed automatically when nobody is aboard and nobody is still
         * awaiting a decision, so these numbers decide when forgetfulness is tidied up — never
         * whether a journey with people in it is ended. See
         * {@see \App\Domains\Trip\Actions\AutoFinishTripsAction}.
         */
        'auto_finish_grace_minutes' => 20,

        /*
         * The driver-not-started ladder, in minutes after departure (Feature 03 v5 §240: "+1m
         * reminder; +5m passenger warning; +10m violation/escalation; +20m auto-EXPIRED only if
         * never started").
         *
         * 🔴 These are v5's own numbers rather than a judgement, which is why they are stated
         * without an argument for each. What they are NOT is the on-time rule:
         * `on_time_threshold_minutes` (ten) decides whether a driver is marked late, and these
         * decide when the people waiting for her are told and when the morning is written off.
         * One is about her record; the other is about somebody standing in a street.
         *
         * ⚠️ Nothing between the rungs is retried or escalated on its own — see
         * {@see \App\Domains\Trip\Actions\SweepDelayedTripsAction}.
         */
        'delay_driver_reminder_minutes' => 1,
        'delay_passenger_warning_minutes' => 5,
        'driver_late_for_pickup_minutes' => 5,
        'delay_violation_minutes' => 10,
        'delay_expiry_minutes' => 20,
        'still_driving_extension_minutes' => 15,

        /*
         * How late a run may set off and still count as on time.
         *
         * 🔴 This number decides what `on_time_rate` means, and that figure is shown to
         * strangers deciding whether to get into somebody's car. Ten minutes because
         * Cairo traffic is not a character flaw: a driver who leaves at 07:12 for an
         * 07:05 departure kept her promise, and scoring her as late would make the
         * number measure the city rather than the person.
         */
        'on_time_threshold_minutes' => 10,

        /*
         * How late a run may ARRIVE against the driver's promised arrival and still count as on
         * time. Product decision, 2026-10-16: five minutes.
         *
         * 🔴 Tighter than the ten allowed for departure, and deliberately so. Leaving late is
         * partly the city's fault; arriving late against a time SHE chose and published is a
         * promise she made to somebody planning a working day around it. The passenger's whole
         * reason for picking a commute over a taxi is that the arrival is predictable.
         *
         * A run whose day carries no promise is not measured against this at all — no promise, no
         * breach. See `CompleteTripAction::recomputeOnTimeRate()`.
         */
        'arrival_tolerance_minutes' => 5,

        /*
         * Which definition of `on_time_rate` a stored figure was computed under.
         *
         * 🔴 Bumped whenever the rule changes — a new tolerance, a new numerator, a new exclusion.
         * Without it, a percentage whose DEFINITION moved is indistinguishable from a driver who
         * got worse, and v3 asks for exactly this: "expose metric version and counts to avoid
         * silently changing scores."
         *
         * 2 = departure within `on_time_threshold_minutes` AND, where a promise exists, arrival
         * within `arrival_tolerance_minutes`. (1 was departure alone.)
         */
        'on_time_metric_version' => 2,

        /*
         * The wait timer's grace period — Bible §7, "5 minutes".
         *
         * 🔴 A passenger who is two minutes away is not a no-show, and a driver who
         * waits for everybody is late for four other people. This number is the whole
         * of that compromise, which is why it belongs in settings the dashboard can
         * move rather than in the code that enforces it.
         */
        'wait_grace_seconds' => 300,

        /*
         * 🔴 How close the driver must be to a passenger's pickup for "I've arrived" to be accepted
         * (TRIP-10, decision C14: 150 m). Fees hang off the grace that arrival starts — lateness,
         * no-show — so a driver must not be able to tap "arrived" two kilometres away and then
         * charge somebody for not being at the kerb.
         *
         * (`wait_extension_seconds` lived here. The "+2 min" extension was removed — TRIP-11, B7:
         * every passenger gets the same grace, and nobody can stretch or shorten it.)
         */
        'arrival_radius_meters' => 150,

        /*
         * How long a passenger has to say "that is not right" about a trip they were
         * marked present for.
         *
         * 🔴 This is the safeguard that makes decision D18 acceptable at all. D18 lets
         * the DRIVER decide whether a passenger travelled — which means one party
         * decides the other's bill. The Master Plan (§15.6) pairs it with a 24-hour
         * dispute window and a two-hour delay before any money moves, and without those
         * two the decision is just an unchecked charge.
         */
        'dispute_window_hours' => 24,

        /*
         * How long after a driver confirms attendance before collection begins
         * (Master Plan §15.6, safeguard 3). Reduces human error: a driver who taps the
         * wrong passenger has two hours to notice before anybody is charged.
         *
         * Not acted on until Phase 8 — recorded here because the number belongs with
         * the others it is part of a set with.
         */
        'settlement_delay_hours' => 2,

        /*
         * Live location (Chapter 8, pitfall #46).
         */

        /*
         * How many positions one request may carry.
         *
         * A client buffers while it has no signal, so a batch after a tunnel is legitimately
         * large — but the cap is what stops a single request queueing a hundred thousand rows
         * for insert. Sixty is ten minutes of pings at five-second intervals, which is longer
         * than any tunnel on the Ring Road.
         */
        'location_batch_max' => 60,

        /*
         * How far in the future a device's clock may be and still be believed.
         *
         * `recorded_at` is the DEVICE's time, which is not ours. Phone clocks are routinely a
         * few seconds out, so rejecting those would throw away honest data — but a point
         * timestamped an hour from now is either a broken clock or a fabrication, and either
         * would poison the trail a dispute is read from.
         */
        'location_clock_skew_seconds' => 120,

        /*
         * The worst accuracy worth keeping, in metres.
         *
         * A phone with no satellite fix guesses from cell towers and can be kilometres out.
         * Drawing those puts the car in the wrong district on a passenger's map, and storing
         * them makes the dispute trail worse rather than better. 500m is generous: a real GPS
         * fix in a city is 5–50m, and the loose readings this rejects are the ones that were
         * never about this street.
         */
        'location_max_accuracy_meters' => 500,

        /*
         * 🔒 How long a GPS trail is kept — ERD §23.4: **90 days**.
         *
         * A legal and ethical boundary, not a tuning knob. `trip_locations` is a
         * minute-by-minute record of where a real person was, kept for one reason: a no-show
         * dispute has no other evidence. The dispute window is 24 hours and a support case
         * takes days, not months — so anything past this is a record with no purpose left,
         * which is the definition of data that should not exist.
         */
        'location_retention_days' => 90,

        /*
         * How far off the published route counts as a deviation, in metres.
         *
         * 🔴 This number decides when the platform says something is wrong, so both mistakes it
         * can make are expensive. Too small and it fires on a diversion round roadworks, a
         * one-way system, or a phone's own error — and an alert that cries wolf is an alert
         * everybody learns to dismiss, including on the morning it matters. Too large and a car
         * genuinely going the wrong way is never flagged.
         *
         * A kilometre, because a driver choosing a different street is not a deviation and a
         * driver a kilometre off the corridor is. Checked only while the run is IN PROGRESS: on
         * the way to collect people, being off the direct line is the job.
         */
        'deviation_threshold_meters' => 1_000,

        /*
         * How long a car on the road may go without sending a position before the live board
         * flags it (Phase 13).
         *
         * A phone in a tunnel goes quiet for a minute and that is nothing; a phone that has
         * been quiet for several is a flat battery, a revoked permission, or something worse,
         * and the person watching the board cannot tell which without asking. Two minutes is
         * twenty-four missed five-second pings — long enough that the Ring Road's tunnels do
         * not trip it, short enough that a real silence is on the screen while it still
         * matters.
         */
        'gps_silence_alert_seconds' => 120,

        'live_route_refresh_seconds' => 300,

        'live_route_off_meters' => 75,

        'passed_stop_meters' => 300,
    ],

    /*
     * Safety (Chapter 10, Phase 11).
     */
    /*
    |--------------------------------------------------------------------------
    | Ratings (Phase 10, Bible §9)
    |--------------------------------------------------------------------------
    */
    'rating' => [
        /*
         * 🔴 How long a completed journey stays rateable — and the same window after which a
         * one-sided rating is revealed anyway.
         *
         * ONE number, not two. The Bible says a rating becomes visible when both parties have
         * rated "or seven days pass". If submission outlived that window, somebody could wait for
         * the reveal, read what the other person wrote, and only then write theirs — double-blind
         * defeated through the front door. So the window that reveals is the window that closes.
         */
        'window_days' => 7,

        /*
         * How long somebody may still change what they wrote, in minutes.
         *
         * 🔒 This is for fixing a typo, and nothing more. It is bounded by something stronger than
         * its own length: an edit is refused the moment the rating becomes visible, whatever the
         * clock says — otherwise "rate, wait for the reveal, read theirs, revise mine" would be a
         * legitimate API call.
         */
        'edit_window_minutes' => 15,
    ],

    /*
     * Notifications (Chapter 11, Phase 12).
     */
    'notifications' => [
        /*
         * Which push transport sends to phones (D-0023: FCM, with the APNs key uploaded to the
         * Firebase project for iPhone).
         *
         *   - `log` (the default): nothing reaches a phone. Every message still lands in the
         *     member's in-app inbox, and each push row records `no_push_provider`. What tests and
         *     every development machine run.
         *   - `fcm`: FCM HTTP v1, credentials in `services.fcm` (FcmPushSender).
         */
        'push_driver' => env('RAFEEQ_PUSH_DRIVER', 'log'),

        /*
         * "Your commute leaves in an hour" / "…in 10 minutes" (Feature 03 files §8), to the driver
         * and every confirmed passenger. Minutes before the day's departure.
         *
         * Sent by `trips:send-reminders` every minute, once each, stamped on the day. When a seat
         * is confirmed inside the final window, only the final reminder is sent — two buzzes a
         * minute apart about the same departure is noise.
         */
        'trip_reminder_early_minutes' => 60,
        'trip_reminder_final_minutes' => 10,
    ],

    /*
     * Trip chat (Chapter 11 §Trip Chat): one conversation per booking, between that day's
     * passenger and driver, for "pickup clarification, arrival updates, minor delays" — and
     * explicitly "not intended for long-term messaging". These numbers are what keep it that.
     */
    'chat' => [
        // How long before departure the conversation opens. A recurring member's booking three
        // weeks out does not need a channel open for three weeks.
        'opens_hours_before' => 24,

        // How long after the journey ends it stays open — "the trip plus a grace period", for
        // "I left my umbrella in your car".
        'grace_minutes' => 60,

        // When a run never records its end, how long after departure the conversation closes
        // anyway. Without this a run nobody completed would keep its chat open for ever.
        'max_hours_after_departure' => 12,

        // Per sender, per minute. Generous for "I'm here / where are you"; tight for flooding.
        'messages_per_minute' => 20,

        'typing_interval_seconds' => 3,
    ],

    'safety' => [
        /*
         * Night escort mode (Master Plan §170: "auto-arms 9 PM–5 AM, with monitoring from the
         * operations team"). 1 = every corridor is armed each night; 0 = only what staff arm by
         * hand. The Bible names this key: `safety.night_escort_enabled`.
         */
        'night_escort_enabled' => 1,

        // The night window, in Cairo hours. Ends the next morning.
        'escort_starts_hour' => 21,
        'escort_ends_hour' => 5,

        /*
         * How long somebody has to take back an SOS before it is treated as real.
         *
         * 🔴 The countdown runs on the PHONE and the row is written the instant the button is
         * pressed — see TriggerSosAction for why that order is deliberate. This number is what the
         * client counts down and what gets copied onto the row, so a review months later can ask
         * "how long did she have to cancel" and get the answer that was true then.
         *
         * Ten seconds: long enough to notice a pocket press, short enough that somebody who meant
         * it is not watching a progress bar while it matters.
         */
        'sos_countdown_seconds' => 10,

        /*
         * How many emergency contacts one person may keep.
         *
         * A limit because this list is who gets told where somebody is, and an unbounded one is a
         * way to broadcast a person's movements to a crowd.
         *
         * Three, by partner decision (Feature 03 files X-6, SAFE-14: "up to 3"). It was five.
         * Lowering it removes nobody: the cap is checked only when a contact is ADDED, so somebody
         * who already keeps four or five keeps them all and simply cannot add another until she is
         * below three. Taking a trusted contact away from a person without asking would be the
         * worse failure.
         */
        'max_emergency_contacts' => 3,

        /*
         * How long after a journey a problem with it can still be reported, in hours (SAFE-08:
         * "reported within 24h", Feature 03 files X-7).
         *
         * Measured from the END of that journey — when the run finished, or, for a morning that
         * never ran, from when it should have left. Only a report tied to a booking has a journey
         * to measure from; a report about somebody impersonating a Rafeeq driver has none and is
         * always accepted. See ReportIncidentAction.
         */
        'report_window_hours' => 24,

        /*
         * How many reports one person may file in an hour.
         *
         * Chapter 10 §Security asks for this by name ("prevent false incident spam",
         * "rate-limit reports"). Deliberately generous: somebody in a genuinely bad situation may
         * file two or three in quick succession, and the failure mode to avoid is refusing a real
         * report — not admitting a spurious one, which a human reads and closes.
         */
        'reports_per_hour' => 10,

        /*
         * 🔒 How long evidence attached to a report is kept, in days.
         *
         * Longer than a GPS trail because a report can become a legal matter and the file IS the
         * evidence, but still bounded: photographs of an incident involving identifiable people are
         * not something to hold for ever by default.
         */
        'evidence_retention_days' => 365,

        /*
         * 🔒 How many files one report may carry.
         *
         * A cap at all, because `incident_evidence` is never deleted: anything written there is
         * written for a year, so an unbounded upload path is an unbounded commitment. Five is more
         * than any real report needs — a photo of the damage, a screenshot of the messages — and
         * few enough that a bored client cannot fill a bucket.
         *
         * Generous on purpose about which five: the limit refuses the sixth file, never the report.
         */
        'max_evidence_per_incident' => 5,

        /*
         * The largest single evidence file, in kilobytes.
         *
         * Smaller than an identity document's allowance, because this is a photograph taken in the
         * moment rather than a scan a reviewer has to read small print on — and the bytes are
         * re-encoded and downscaled before storage anyway.
         */
        'max_evidence_size_kilobytes' => 6144,

        /*
         * How long after a journey ends a live-share link keeps working, in minutes.
         *
         * A grace rather than an instant cut-off: a contact who opens the link as the car pulls
         * in should see it arrive rather than an expired page, and "the trip ended" is a moment
         * the driver chooses — which can be a few minutes after everybody is actually home.
         */
        'live_share_grace_minutes' => 15,

        /*
         * 🔒 The ceiling on a share whose journey has not finished yet.
         *
         * The link has to expire at SOME point even if the driver never taps "complete" — and
         * that point is the difference between a safety feature and a standing window onto
         * wherever somebody goes next. Three hours is longer than any commute in the product and
         * short enough that a forgotten run does not leave a live link open all evening.
         */
        'live_share_max_minutes' => 180,

        'auto_share_enabled' => 1,

        'auto_share_driver' => env('RAFEEQ_AUTO_SHARE_DRIVER', 'log'),

        /*
         * Reserved test numbers (owner decision, 2026-11-21): they can be added as trusted
         * contacts and picked for auto-share like any other, and no SMS is ever sent to them,
         * for the "added you" notice or for a live-trip share. Comma-separated E.164.
         */
        'silent_phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('RAFEEQ_SILENT_PHONES', '+201000000000'))))),
    ],

    /*
     * The automatic seat price (P-1 → P-5; PAY-41 → PAY-44, PAY-48; D-0016, D-0025, D-0026).
     *
     *     base       = route km × km rate (Standard or Comfort, from the car's tier)
     *     share      = base ÷ max(approved seats, min_seat_divisor)          never rounded
     *     commission = max(commission_rate × share, min_commission)
     *     seat price = share + commission, rounded to the nearest step; a price exactly halfway
     *                  rounds DOWN, unless rounding down would leave RAFEEQ under the minimum,
     *                  in which case it rounds UP. The rounding difference is RAFEEQ's.
     *
     * Every figure is an admin setting (ADM-06) read through
     * {@see \App\Domains\Commute\Support\PricingSettings}, and each generated trip day freezes the
     * values it was priced with (PAY-44) — so moving one here reaches only days generated after.
     *
     * 🔴 The commission is ADDED ON TOP of the driver's share, not taken out of it (PAY-48). The
     * driver of a full 3-seat car on a 40 km Standard route keeps 300 EGP whatever the rate is.
     */
    'pricing' => [
        // PAY-42: 7.5 EGP a kilometre for a Standard car.
        'km_rate_standard_piastres' => 750,

        // PAY-42, PROF-26: 10 EGP a kilometre for a car with the Comfort badge.
        'km_rate_comfort_piastres' => 1_000,

        'commission_rate_percent' => 20,

        // PAY-48: RAFEEQ takes at least 8 EGP a seat, so a short trip still earns something.
        'min_commission_piastres' => 800,

        // PAY-43, item 32 of 2026-11-23: a fraction is rounded UP to the next whole pound.
        'rounding_step_piastres' => 100,

        // D-0025 (b): the share is divided by the approved seats, but never by fewer than 3.
        'min_seat_divisor' => 3,
    ],

    'places' => [
        'merge_metres' => 30,
        'shared_pin_metres' => 50,
        'shared_pin_users' => 3,
        'nearby_radius_metres' => 5000,
        'search_radius_metres' => 50000,
        'default_limit' => 8,
        'max_limit' => 20,
        'google_coords_keep_days' => 30,
        'google_coords_refresh_days' => 27,
        'refresh_batch' => 500,
    ],

    'search' => [
        'count_cache_seconds' => 300,
        'popular_radius_meters' => 5000,
    ],

    'geo' => [
        /*
         * DEPLOY-ONLY. Which routing engine answers geographic questions.
         *
         * `straight_line` needs no provider and no API key: it draws straight
         * lines and assumes an average speed. Unlike the OTP and virus-scan
         * stand-ins it does NOT refuse to run in production — a rough travel
         * estimate is a degraded product, while a provider outage taking
         * publishing down entirely would be a broken one.
         */
        'engine' => env('RAFEEQ_GEO_ENGINE', 'straight_line'),

        /*
         * DEPLOY-ONLY. Google Routes API v2 (`RAFEEQ_GEO_ENGINE=google`). The key itself lives in
         * `config/services.php` (`GOOGLE_MAPS_API_KEY`), never here.
         *
         * `timeout_seconds` is short on purpose: every caller falls back to the straight-line
         * estimate when Google does not answer, so waiting longer only makes a driver stare at a
         * spinner for an answer that will be the fallback anyway.
         */
        'google' => [
            'endpoint' => env('GOOGLE_ROUTES_ENDPOINT', 'https://routes.googleapis.com/directions/v2:computeRoutes'),
            'timeout_seconds' => 5,
        ],

        /*
         * Traffic-aware durations ("arrive by 09:00 on a Sunday") are cached per local weekday and
         * per slice of the clock, because Cairo's traffic repeats by the week and not by the date:
         * 08:40 on one Sunday is the same road as 08:40 on the next. The slice is how coarse that
         * is; the lifetime is deliberately far shorter than `route_cache_days`, because a duration
         * goes stale (pitfall #20) and a distance does not.
         */
        'traffic_bucket_minutes' => 15,
        'traffic_cache_hours' => 72,
        // The zone the slice above is read in. Commutes are Cairo commutes (`commute_schedules`
        // defaults to it), and the bucket must follow the wall clock across DST, not UTC.
        'traffic_timezone' => 'Africa/Cairo',

        /*
         * How long a cached route stays usable. The DISTANCE between two places
         * does not change, so this can be generous; travel time does, which is
         * why the two are cached separately (see CachingGeoEngine).
         */
        'route_cache_days' => 30,

        'read_budget_ms' => 1500,
        'provider_breaker_seconds' => 30,

        'walk_meters_per_minute' => 80,
        'walk_detour_factor_percent' => 130,
        'walk_cache_days' => 30,

        'road_keep_days' => 30,
        'road_refresh_days' => 7,

        'area_radius_metres' => ['district' => 4000, 'city' => 8000],

        'near_label_metres' => 1000,

        /*
         * How far outside a route's own extent the search box reaches, so a
         * passenger near the road still matches it. Too small is the one error
         * that cannot be recovered downstream: an offer outside its own box is
         * invisible to a search standing next to it.
         */
        'search_margin_metres' => 2000,

        // How far from a pickup point a corridor's origin may sit and still be
        // considered the same corridor.
        'corridor_match_metres' => 3000,
    ],

    /*
    |--------------------------------------------------------------------------
    | The transactional outbox (Feature 03 v5)
    |--------------------------------------------------------------------------
    */
    'outbox' => [
        /*
         * How long a PUBLISHED event is kept. An unpublished one is never pruned — see
         * `OutboxEvent::prunable()`: pruning by age alone would delete the single row that proves
         * the mechanism failed, which is the only row anybody would want to find.
         *
         * Fourteen days, matching the push delivery log: these rows are a delivery record and
         * nothing is read off them afterwards.
         */
        'keep_published_days' => 14,

        'queue' => env('RAFEEQ_OUTBOX_QUEUE', 'high'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reliability (Feature 03 v5)
    |--------------------------------------------------------------------------
    |
    | The score v5 routes to a monthly admin review, a temporary suspension and a
    | permanent ban. Derived from `reliability_events` on every read — never stored as a
    | running total, because a number that can end an account has to be reconstructible
    | line by line in front of whoever is ending it.
    */
    'reliability' => [
        'appeal_answer_days' => 2,
        /*
         * 🔴 **The weights decided by the partners on 2026-10-31** (Feature 03 files X-3, decisions
         * D3/D4, Q-067). They replace the placeholders this block used to ship. Points LOST per
         * event; a member starts at 100.
         *
         *   | Event                                   | Driver | Passenger |
         *   |-----------------------------------------|--------|-----------|
         *   | No-show                                 | −10    | −5        |
         *   | Cancel < 10h before (or a late cancel)  | −5     | −2        |
         *   | Cancel 10–16h before                    | −3     | —         |
         *   | Cancel ≥ 16h before                     | −1     | 0         |
         *   | Lateness                                | −2     | −1        |
         *   | Ends a trip for "other reason"          | −8     | —         |
         *
         * ⚠️ **Only a number for now: it suspends nobody and gates nothing** (D4). Nothing in the
         * codebase reads the score to refuse anything; it is shown to its owner and to the monthly
         * review. Each is an admin setting (ReliabilitySettings), and the weight in force is
         * SNAPSHOTTED onto every event, so changing one never rewrites somebody's history.
         *
         * Which event kind takes which weight is in ReliabilityEventKind::weight(). A driver's
         * cancellation weight depends on the notice she gave, measured from the event to the day's
         * departure: the boundaries are `late_cancellation_hours` (10) and the schedule lock
         * (`fees.driver_cancel_free_hours`, 16) — the same lock after which nothing on the day may
         * change without every passenger's yes.
         */
        'weights' => [
            // A driver who never came for her: the morning expired, or she gave up waiting.
            'driver_no_show' => 10,
            // Recorded by the driver who was there.
            'passenger_no_show' => 5,
            'driver_cancel_short_notice' => 5,
            'driver_cancel_mid_notice' => 3,
            'driver_cancel_long_notice' => 1,
            /*
             * The passenger's only cancellation weight. Her 10–16h cancellation is "—" and her
             * ≥ 16h one is 0 in the table, so neither is recorded at all — see
             * `late_cancellation_hours` below.
             */
            'passenger_cancel_short_notice' => 2,
            // The driver still had not set off at the violation rung (+10 min), once per morning.
            'driver_late' => 2,
            'driver_false_unpaid_report' => 5,
            // She kept the car waiting and boarded (attendance LATE).
            'passenger_late' => 1,
            /*
             * The driver stopped a run that had set off (Cancel Active Trip). The table weighs only
             * the "other reason" ending; the reason list arrives with F-13 (another workstream),
             * and until it does every such ending is weighed as "other reason".
             */
            'driver_ended_trip' => 8,
        ],

        /*
         * How far back the SCORE looks. The rows themselves are permanent — v5: "Score/history
         * persist after reinstatement" — and a cancellation from two years ago is part of somebody's
         * history without being part of whether she can be relied on this month.
         *
         * Ninety days (X-3; it was 180): the same window SAFE-20's "no fees in 90 days" uses, so
         * the two numbers a member is judged on look back over the same stretch of her life.
         */
        'window_days' => 90,

        /*
         * The short-notice boundary: a cancellation fewer than this many hours before departure is
         * "< 10h" in the weights table.
         *
         * For a PASSENGER it is also the line below which her own cancellation is recorded at all
         * (her 10–16h and ≥ 16h weights are nothing). Cancelling a week out costs nobody anything —
         * the seat goes back to the waiting list and somebody takes it.
         */
        'late_cancellation_hours' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | The external map button (Feature 03 v5 §4)
    |--------------------------------------------------------------------------
    */
    'maps' => [
        /*
         * DEPLOY-ONLY. Where `View Route in Google Maps` points.
         *
         * The documented cross-platform Directions form, which the Maps app answers when it is
         * installed and a browser answers when it is not — so the web fallback v5 asks for needs no
         * platform guessing on our side.
         */
        'directions_url' => env('RAFEEQ_MAPS_DIRECTIONS_URL', 'https://www.google.com/maps/dir/'),

        /*
         * 🔴 How many INTERMEDIATE stops one Directions link may carry.
         *
         * Nine is Google's documented ceiling for the URL API, and v5 is explicit that we "MUST
         * NOT promise that an arbitrary number of stops can always be passed in one Google Maps
         * deep link". Beyond this the itinerary is returned as ordered segments instead, each
         * inside the limit — never as a truncated link that looks complete.
       q      *
         * A commute's own seat count keeps it reachable in practice: nine waypoints is four
         * passengers' pickups and drop-offs plus one, and `vehicle_maximum_seats` is eight. It is
         * configurable because the limit belongs to a third party and may move.
         */
        'max_waypoints' => 9,
    ],

    'driver' => [
        'paper_warning_days' => 30,
        'paper_reminder_first_days' => 30,
        'paper_reminder_second_days' => 7,
        // Chapter 3 §7: "vehicle year configurable". The floor is a policy
        // decision about what the platform is willing to put passengers in,
        // not a technical limit.
        'vehicle_minimum_year' => 2005,

        // §7: "seats between 2 and 8". This is the vehicle's TOTAL seats
        // including the driver; bookable seats are always one fewer.
        'vehicle_minimum_seats' => 2,
        'vehicle_maximum_seats' => 8,

        'maximum_vehicles_per_driver' => 3,

        /*
         * The fewest approved seats an admin may give a car at verification (PROF-28: "at least
         * 3"). An admin setting — see VehicleSettings.
         */
        'min_approved_seats' => 3,

        /*
         * DEPLOY-ONLY. The most approved seats the review form accepts. A guard-rail against a
         * slip of the keyboard (30 for 3), not a policy: no car in the product sells more.
         */
        'max_approved_seats' => 7,

        /*
         * A licence must still be valid this far into the future before an
         * application is accepted. Reviewing takes 24–48 hours (§4), so a
         * licence expiring tomorrow would be approved and immediately
         * worthless — and the driver would have published commutes by then.
         */
        'licence_minimum_validity_days' => 30,
    ],

    'profile' => [
        /*
         * ASSUMPTION, flagged for product/legal sign-off: Chapter 2 §17.3
         * requires a minimum age ("do not allow users below the minimum
         * supported age") but never states the number, and neither do the
         * Master Plan nor the Bible. 18 is used because it is the age of
         * legal majority in Egypt and the minimum driving-licence age, so it
         * is the only figure that works for drivers and passengers alike.
         *
         * Runtime-tunable precisely BECAUSE it is an assumption: when the
         * real policy lands it is a dashboard edit, not a release.
         */
        'minimum_age_years' => 18,

        // Chapter 2 §17.3: "two to fifty characters". Ceiling: `users
        // .full_name` is varchar(100), so a max above 100 would truncate.
        'full_name_min_length' => 2,
        'full_name_max_length' => 50,
    ],

    'auth' => [

        'otp' => [
            /*
             * DEPLOY-ONLY — never expose this in the admin dashboard.
             *
             * Which transport actually delivers the code. `log` writes it to the
             * log and refuses to run in production on purpose, so shipping
             * without a real provider fails loudly instead of silently
             * swallowing every code. `http` is the SMS gateway below (F1-6) —
             * the provider is still a business choice (open question #2 in
             * RAFEEQ_MASTER_PLAN.md §19), so it speaks the shape most Egyptian
             * gateways share and is configured rather than coded per provider.
             */
            'driver' => env('RAFEEQ_OTP_DRIVER', 'log'),

            /*
             * Akedly's channel for the code when staff have not chosen one on the dashboard
             * (Settings → Sign-in → Code channel): `auto` lets Akedly pick (WhatsApp, then SMS),
             * `sms` or `whatsapp` forces one. Forcing needs "Let users choose the channel" on in
             * the Akedly integration; when Akedly refuses, the send falls back to `auto`.
             */
            'channel' => env('RAFEEQ_OTP_CHANNEL', 'auto'),

            /*
             * DEPLOY-ONLY. The SMS gateway `driver = http` posts to (F1-6). What a provider
             * hands over when the account is opened: an endpoint URL, an API key, and an
             * approved sender name (Egyptian networks drop messages from an unregistered one).
             *
             * `fields` maps our three values onto the provider's own parameter names, because
             * that is the only thing that differs between most gateways — and changing an env var
             * is safer than shipping a class per provider we have not signed with yet.
             */
            'sms' => [
                'url' => env('RAFEEQ_SMS_URL'),
                'api_key' => env('RAFEEQ_SMS_API_KEY'),
                'sender' => env('RAFEEQ_SMS_SENDER', 'Rafeeq'),
                // `bearer` sends the key as `Authorization: Bearer …`; `field` sends it in the body.
                'auth' => env('RAFEEQ_SMS_AUTH', 'bearer'),
                'fields' => [
                    'to' => env('RAFEEQ_SMS_FIELD_TO', 'to'),
                    'message' => env('RAFEEQ_SMS_FIELD_MESSAGE', 'message'),
                    'sender' => env('RAFEEQ_SMS_FIELD_SENDER', 'sender'),
                    'api_key' => env('RAFEEQ_SMS_FIELD_API_KEY', 'api_key'),
                ],
                'timeout_seconds' => 10,
            ],

            /*
             * DEPLOY-ONLY. A fixed code, so a shared server can be signed into while there
             * is still no SMS provider.
             *
             * 🔴 Why this exists at all: the only transport writes the code to the log, and
             * an external team working against a deployed instance cannot read a log. Without
             * this they reach the OTP screen and stop — so the choice is between a fixed code
             * and the team being blocked entirely.
             *
             * 🔒 And why it is safe to have in the codebase: `RequestOtpAction` refuses it in
             * production, checking the ENVIRONMENT rather than this value. Config is exactly
             * what a wrong deploy gets wrong, so a forgotten `RAFEEQ_DEV_OTP_CODE` in a
             * production `.env` changes nothing. Same guard, same reasoning, as
             * `LogOtpSender` refusing to run there.
             *
             * Null disables it and every code is random again. It must be exactly
             * `auth.otp.length` digits — anything else and nobody could sign in, which is
             * why the Action throws rather than letting it through.
             */
            'dev_fixed_code' => env('RAFEEQ_DEV_OTP_CODE'),

            /*
             * DEPLOY-ONLY. The store-review sign-in (F1-1): ONE phone number that always takes
             * ONE fixed code, so an Apple or Google reviewer can get past the OTP screen of the
             * production app without a phone that receives our SMS.
             *
             * 🔴 Unlike `dev_fixed_code`, this one works in production — that is where the
             * reviewers are. What keeps it safe is how small it is: it opens exactly the account
             * at this number and nothing else, no SMS is sent (the number is not a real person's),
             * every use is logged as a warning and a security event, and the rate limits, the
             * resend cooldown and the attempt cap are untouched. `rafeeq:review-accounts` seeds
             * the account it opens.
             *
             * Both must be set or neither does anything. The code must be exactly
             * `auth.otp.length` digits; anything else throws, for the same reason the dev code does.
             */
            'review_phone' => env('RAFEEQ_REVIEW_PHONE'),
            'review_code' => env('RAFEEQ_REVIEW_OTP'),

            'fixed_codes' => env('RAFEEQ_FIXED_OTP'),

            // Chapter 2 §23.2 shows a six-digit code. This is the OTP, not the
            // local PIN (which is four digits per MASTER_PLAN §13).
            'length' => 6,

            // Chapter 2 §12: "2 to 5 minutes" lifetime, "30 to 60 seconds"
            // resend cooldown. Feature 01 v3 (AUTH-07) settles the lifetime at
            // the top of that range: five minutes.
            'ttl_seconds' => 300,
            'resend_cooldown_seconds' => 45,

            // AUTH-08: three wrong codes, then the number is locked for five
            // minutes — for that purpose, on every challenge, not just the
            // burnt one. Without the timed lock, "request a new code" was an
            // instant reset and the attempt cap only cost a resend.
            'max_attempts' => 3,
            'lock_seconds' => 300,
            'max_resends' => 3,
        ],

        'session' => [
            // Short-lived access token + long-lived rotating refresh token
            // (Chapter 2 §23.3). Keep the access window small: a stolen-device
            // revocation (scenario G) only bites once the access token dies.
            // Exactly the figures in the Bible's §1.3 walkthrough.
            'access_ttl_minutes' => 15,
            'refresh_ttl_days' => 60,
        ],

        /*
         * 🔴 The `pin` block is gone. The local PIN left the MVP (Feature 01 v3 §10): the app no
         * longer asks for one, `devices.has_local_pin` is dropped, and the two launch-router values
         * that existed only to serve it — CREATE_PIN and LOCAL_SECURITY_SETUP_OR_HOME — went with
         * it. Session restore is now silent: a valid refresh token gets you in, an expired one
         * returns you to the phone screen, and nothing is asked in between.
         */

        /*
         * Abuse controls (Chapter 2 §26, scenario D). Three independent axes:
         * one phone cannot be harassed with SMS, one IP cannot enumerate, and
         * one challenge cannot be brute-forced.
         */
        'rate_limits' => [
            'otp_requests_per_phone_per_hour' => 5,
            'otp_requests_per_ip_per_hour' => 20,
            'otp_verifications_per_challenge_per_minute' => 10,
        ],
    ],

    /*
     * How long rows are kept before `model:prune` deletes them (ERD §18). Legal and privacy policy,
     * not tuning — so here rather than in platform_settings, where a dashboard toggle could quietly
     * extend how long the platform holds people's messages.
     */
    'retention' => [
        'otp_challenges_days' => 7,
        'notifications_days' => 90,
        'messages_days' => 90,
        'security_events_months' => 24,
        'admin_actions_months' => 24,

        /*
         * Recent searches (Feature 03 v5). v5 gives no number, so this is a policy decision stated
         * here rather than buried in the model.
         *
         * 🔒 Ninety days, matching the shortest log tier on this list, because a search history is
         * a record of where somebody lives and works that exists only to save her typing — the
         * weakest reason to keep anything, so the shortest lifetime. Measured from when a search was
         * FIRST made, never from the last time she re-ran it.
         */
        'search_history_days' => 90,
    ],

    'support' => [
        'expected_reply_minutes' => 60,
        'email' => env('RAFEEQ_SUPPORT_EMAIL', 'sahla.aao007@gmail.com'),
        'working_hours_en' => null,
        'working_hours_ar' => null,
        'response_time_en' => null,
        'response_time_ar' => null,
        // Support chat hours, Cairo time, every day: open from `chat_opens_hour`:00 until
        // `chat_closes_hour`:00. Outside them a member can still write, and gets one auto-reply.
        'chat_opens_hour' => 9,
        'chat_closes_hour' => 21,
    ],

    'testing' => [
        'api' => (bool) env('RAFEEQ_TESTING_API', false),
        'phone_prefixes' => array_values(array_filter(array_map('trim', explode(',', (string) env('RAFEEQ_TESTING_PHONE_PREFIXES', '+20102000,+2010555'))))),
        'fault_limit' => 10,
        'fault_ttl_seconds' => 300,
        'instapay' => [
            'link' => 'https://ipn.eg/S/rafeeq.test/instapay/0',
            'handle' => 'rafeeq.test@instapay',
            'wallet' => '01000000000',
            'displayName' => 'Rafeeq (test)',
        ],
        'cast' => [
            '+201020000001' => ['fullName' => 'Ahmed Story', 'publicFirstName' => 'Ahmed'],
            '+201020000002' => ['fullName' => 'Nour Story', 'publicFirstName' => 'Nour'],
            '+201020000003' => ['fullName' => 'Mariam Story', 'publicFirstName' => 'Mariam'],
            '+201020000004' => ['fullName' => 'Karim Story', 'publicFirstName' => 'Karim'],
            '+201020000005' => ['fullName' => 'Laila Story', 'publicFirstName' => 'Laila'],
            '+201020000006' => ['fullName' => 'Salma Story', 'publicFirstName' => 'Salma'],
            '+201020000007' => ['fullName' => 'Hana Story', 'publicFirstName' => 'Hana'],
            '+201020000008' => ['fullName' => 'Omar Story', 'publicFirstName' => 'Omar'],
        ],
    ],

    /*
     * The nightly backup (`rafeeq:backup`): the database, gzipped, and everything under
     * storage/app (identity documents, report evidence), each night at 23:55 Cairo time.
     *
     * 🔴 On the same disk as the app it guards against a bad migration, a wrong delete or a
     * corrupted table — NOT against losing the server. A copy somewhere else is a separate step.
     *
     * Each run is a folder `YYYY-MM-DD_HHMMSS` with `database.sql.gz`, `files.tar.gz` and a
     * `manifest.json`; folders older than `keep_days` are deleted by the next run.
     */
    'backup' => [
        // Off on staging (RAFEEQ_BACKUP_ENABLED=false): its data is demo data, rebuilt by the demo
        // commands, and not worth the disk. "Back up now" on the System page still works by hand.
        'enabled' => (bool) env('RAFEEQ_BACKUP_ENABLED', true),
        'path' => env('RAFEEQ_BACKUP_PATH', storage_path('backups')),
        'keep_days' => (int) env('RAFEEQ_BACKUP_KEEP_DAYS', 7),
    ],

    /*
     * What the System page asks systemd about: `{prefix}-queue` and `{prefix}-reverb`. Empty means
     * the app folder's name — `rafeeq` for /var/www/rafeeq, `rafeeq-staging` for the staging copy —
     * which is how the VPS units are named (deploy/systemd, CLAUDE.md).
     */
    'ops' => [
        'service_prefix' => env('RAFEEQ_SERVICE_PREFIX', ''),
    ],

];
