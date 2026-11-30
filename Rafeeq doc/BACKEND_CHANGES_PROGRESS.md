# Backend changes (2026-11-28 brief): progress

The brief lives in the app repo: `docs/api/backend-changes/README.md`, `2026-11-28-passenger.md` and
`2026-11-28-driver.md`. This file records, per build step, what was built, every decision taken where the
brief was unclear, deviations, and what is left for later steps. Each step appends its own section.

## Phase 1 · Foundations

Branch `feat/new-design`. Built 2026-11-28.

### Status per item

| Item | Status | Where | Proof (tests) |
|---|---|---|---|
| 0.2 Redis (two stores), Horizon, `read` connection, Pulse | **Done in code; not deployed** | `config/database.php` (`read`, `cache` Redis connection on its own host/port), `config/cache.php` (`redis`, `redis_durable`, `limiter`), `config/horizon.php` (`outbox` supervisor on `high`, `workers` on `high,default`), `config/pulse.php`, `App\Providers\HorizonServiceProvider`, `ReadConnection`, `DEPLOYMENT.md` §6, `.github/workflows/tests.yml` (Redis service; the suite runs with `CACHE_STORE=redis`) | The whole suite on Redis (`CACHE_STORE=redis CACHE_LIMITER=redis_durable REDIS_CLIENT=predis`, 6 processes): 3552 passed, 1 skipped (`ChatTypingTest` › one signal per interval: it `travel()`s past a limiter window, and Redis expires keys on the wall clock). `tests/TestCase.php` gives each parallel process its own Redis databases; CI runs the suite on Redis. `tests/Feature/Admin/QueueDashboardsTest.php` covers Horizon on the dashboard |
| 0.3 Outbox pipeline (`available_at`, live publisher, 30 s backstop, `OutboxEventType`, one path for everything a user is told) | **Done** | `PublishOutboxEvent` job, `PublishOutboxEventAction` (claims with `FOR UPDATE SKIP LOCKED`), `Outbox::record()` dispatches after commit on `high` (delayed to `available_at`), `Notifier::send()` records a `notification` outbox row; the publisher writes the inbox row and queues the push | `tests/Feature/Outbox/OutboxPipelineTest.php` |
| A-01 card resolvers | **Done (resolvers)**; cards on request/booking/offer/proposal/Activity payloads come with their items in later steps | `app/Domains/Card` (enums, `Card`, `SeatRequestCardState`, `BookingCardState`, `SeatOfferCardState`, `ChangeProposalCardState`, `DriveCardState`, `DriverAccountCardState`) | `tests/Unit/Domains/Card/CardStateResolversTest.php` |
| A-02 Home priority | **Done** | `HomePriority`, `PassengerHomeCards`, `DriverHomeCards`; `upNext` + `needsYouCount` on `GET /home` and `GET /driver/home` | `tests/Unit/Domains/Card/HomePriorityTest.php` (P3.3–P6.6, H1–H16); `/home` and `/driver/home` cards covered in `tests/Feature/Card/HomeEtagTest.php` and the aggregate tests |
| A-03 idempotency | **Done** for the push-callable POSTs that exist today | `Idempotent` middleware (`idempotent`), `idempotency_keys`, prune 24 h | `tests/Feature/Card/IdempotencyTest.php` |
| A-04 undo | **Done** (mechanism + driver decline) | `undo_tokens`, `Undo::run()`, `UndoWindow`, `UndoAction`, `POST /undo/{token}`, `RevertSeatRequestRejectAction`, `POST /testing/undo/{token}/expire`, prune 1 h | `tests/Feature/Card/UndoTest.php` |
| A-11 ETag/304 | **Done** for `/home` and `/driver/home` | `user_state_versions`, `UserState::bump()` (one sorted UPDATE), `AggregateEtag` middleware, `NextBoundary` | `tests/Feature/Card/HomeEtagTest.php`, `tests/Feature/Card/UserStateConcurrencyTest.php` |
| A-12 `card.updated` | **Done** | `OutboxEventType::CardUpdated`, `CardChanges` (wired into request, approve, counteroffer, decline counteroffer, reject, waitlist, withdraw, the expiry sweep, waiting-list offers, accept/decline offer, cancel booking) | `tests/Feature/Card/HomeEtagTest.php` (rollback broadcasts nothing; commit broadcasts once) |
| `GeoQueryEngine::walkingRoute()` + walk estimate | **Done** | Google Routes `WALK` (no traffic, no departure time), straight-line fallback, `RouteCache` keyed by origin geohash-8 + stop key, `geo.walk_cache_days`; `WalkEstimate` (Haversine × `geo.walk_detour_factor_percent` ÷ `geo.walk_meters_per_minute`); `Geohash` | `tests/Feature/Geo/WalkingRouteTest.php` |
| BC-9 `one_ride` · `every_week` | **Done** | enum, data migration (reversible), group member role, `isOneRide`, admin labels, seeders, tests, guide | whole suite; migration checked forward and back on a scratch database |
| BC-11 `status` · `intake` · `operation` | **Done (state model)**; pause/delete behaviour is phase 4 | `CommuteOfferStatus`, `CommuteIntake`, `CommuteOperation`, `CommuteOperationReason`, reversible migration, `takingRequests()` / `driving()` scopes, every reader moved | `tests/Feature/Commute/CommuteStatesTest.php`, `SearchHardFiltersTest`, `ScheduledTripGenerationTest`, `DebtCycleTest`; migration checked forward and back |
| Quality gates | **Partial**: the helpers and both gates exist and run in CI; the two pre-brief aggregates are above the 12-query budget, held by a ratchet | `tests/Support/QueryBudget.php`, `aggregateQueryBudget()` in `tests/Pest.php`, `tests/Feature/Card/AggregateBudgetTest.php` | the same file |
| Settings, errors, `/testing/*` | **Done** for phase 1 | settings `ui.undo_seconds`, `geo.walk_meters_per_minute`, `geo.walk_detour_factor_percent`, `geo.walk_cache_days` (groups added: `verification`, `driver`, `attendance`, `geo`, `search`, `ui`); errors `UNDO_EXPIRED`, `IDEMPOTENCY_KEY_REUSED`, `COMMUTE_NOT_TAKING_REQUESTS`; `POST /testing/undo/{token}/expire` | `SettingsTest`, `ConventionsTest`, `OpenApiDocumentTest`, `UndoTest` |
| Mobile API guide | **Done** | §1.12–1.15, 4.7 decline, 4.11 Home, 4.17 testing call, 6.2 `card.updated`, BC-9/BC-11 fields, change log | `MobileApiGuideTest` |

### Decisions taken where the brief was unclear

1. **`OutboxEventType` "extended to every event in these files".** One case, `notification`, whose payload names
   the `NotificationType` (already a closed enum of every push type), plus `card.updated`. A case per push type would
   be a second enum of ~80 values kept in step with `NotificationType` by hand. Notification rows are never
   broadcast (`OutboxEventType::broadcasts()`); their payload holds the wording parameters, which may include a
   first name, exactly as the inbox row does.
2. **`dedupeKey` on every event.** `Notifier::send()` takes an optional `dedupeKey`; new code (and the decline)
   passes a stable one. The existing ~85 producers keep `null` (no dedupe) until their item is rebuilt in a later
   step; adding keys to them blindly could silence legitimate repeats.
3. **Delayed publish.** A row held by an undo window is dispatched with `delay(available_at)`; the row stays the
   source of truth and the 30-second sweep sends it if Redis loses the job ("nothing lives only in Redis"). 0.3
   rule 5 allows delayed jobs for the undo only.
4. **The `card.updated` dedupe key is `card:{userId}:{kind}:{id}:{state_version}`.** The brief's
   `{kind}:{id}:{state_version}` collides when the driver and the passenger share a card and their versions happen
   to be equal.
5. **Order of writes for A-11.** The version bump is one `UPDATE … WHERE user_id IN (…) ORDER BY user_id`; it runs
   before the `card.updated` rows are inserted (the dedupe key needs the new version). Those inserts lock no user
   rows, so the bump is still the last contended write. Version rows are created with the user (`User::created`)
   and backfilled by the migration.
6. **What bumps the ETag version, beyond card changes.** Every successful authenticated write bumps the caller
   (`BumpUserStateOnWrite`; location batches excepted, they change no card), and every inbox row bumps its recipient (the bell badge is on Home). The parts of
   `/home` that depend on other people's trips (top matches, alternatives) are covered by a boundary at most
   `rafeeq.home.etag_max_age_seconds` (300, an ops knob in config, not a product setting) ahead.
7. **`nextBoundaryAt` without running the aggregate.** The boundary computed with a body is cached per
   (surface, user, version, Cairo date) until it passes; a `304` reads only the version and that cache entry.
   A cold cache simply builds the body, so correctness never depends on Redis.
8. **Undo response.** `meta.undo: {token, until}` (the envelope's `data` stays the resource). Revert bumps both
   people's versions but records no `card.updated` (the brief: nothing is ever sent for an undone action).
   A request that moved on since (withdrawn, …) answers `410 UNDO_EXPIRED`.
9. **Idempotency replay** stores the response body as text (`response_json` is `LONGTEXT`), so a replay is byte for
   byte; MySQL's `JSON` type reorders keys. 5xx answers are rolled back and not stored; 4xx answers are stored
   and replayed. The middleware owns the transaction, so the key row and the action commit together.
10. **Push-callable POSTs that exist today**: seat-offer accept/decline (single and group), counteroffer accept,
    change-proposal respond, driver approve, trip start. Counteroffer *keep*, attendance (P-22's new route), skip
    and group approve are new endpoints of later steps and take the middleware when built.
11. **A-01 values the board-less spec leaves open.** Driver closed requests (declined by him, withdrawn by her) use
    `DONE` + `request_expired` with `stepLabel` `declined` / `closed`; a watched route on Home uses `WAITING` +
    `waiting_for_driver` with priority 50; the A-02 examples' `"steps": []` are read as elided (A-01 says
    `steps` is always the four).
12. **A-02 order details.** An answer not yet seen (accepted, declined, no answer, closed) ranks right after
    "needs you" so it is shown before the next booked ride. Unseen answers need P-16's `seen_at`, so in phase 1
    `/home` lists only open requests and offers. `seeAllCount` counts every card of the See all list, the shown one
    included. `label` is `today` when the chosen card is live or today. Driver `homeCard.kind` is `drive`,
    `seat_request` or `account`; `fee_due` shows when the fee is due within 48 h; `paper_ending` reuses the
    checklist's existing `expiring` state; H1 (no trip) is `upNext: null` (D-02's card covers it).
13. **BC-11 mapping.** `commission_unpaid` (today the second-Friday suspension) becomes `intake = paused_for_fee`
    **and** `operation = stopped (debt_unpaid)`; paying sets `intake` back to `open` where the debt suspension is
    lifted (`SuspendForDebtAction::liftIfPaid`), and the driver resumes the drives herself, as today. A rider asking
    on a trip that does not drive gets `404` (search hides it, and a driver on hold must stay hidden); one asking
    while `intake` is not `open` gets `409 COMMUTE_NOT_TAKING_REQUESTS` (also for `paused_for_pause`).
    Approving, waitlisting and counteroffering on a trip that does not drive keep `409 COMMUTE_PAUSED`.
    Pausing still displaces riders at once and stamps `paused_from = today` (phase 4 changes the behaviour);
    pausing a paused trip still answers `COMMUTE_INVALID_TRANSITION` (D-29 introduces `COMMUTE_NOT_PAUSABLE`).
    `status`, `intake` and `operation` come back UPPER_CASE (guide 1.9); `operationReason` lower case.
    `commuteStatus` on request rows is now upper case too.
14. **BC-9 reaches the group member role** (`member` → `every_week`, `trial` → `one_ride`): it is the same fact as
    the commitment and the guide shows it; `commuteType` (`recurring` · `one_time`) is a different concept and stays.
15. **Walking route cache key.** `walkingRoute($from, $to, $stopKey)`: the brief keys by "stop id", so callers pass a
    stop key (a `commute_locations.id`, or a rounded point for a custom pickup). A Google failure falls back to the
    estimate and is not cached.
16. **EXPLAIN gate.** It fails on a full scan of a growing table **that no index could serve** (`type = ALL` and
    `possible_keys` null). On test-sized tables MySQL legitimately prefers a scan even when an index exists, so
    failing on every `ALL` would be noise.
17. **Read connection.** Without a replica (`DB_READ_REPLICA=false`) `read` resolves to the primary's own
    connection object, so reads see their own transaction and tests keep one transaction. `/home`'s one write
    (stamping unseen outcomes) names the primary explicitly.
18. **Pulse and Horizon** live at `/admin/pulse` and `/admin/horizon` behind the dashboard's sign-in, MFA and idle
    rules, for staff with `system.maintain`; both are in the dashboard menu under Configuration.

### Deviations

- **Aggregate query budget.** Part 0.4 says 12. With the realistic data of 0.4, `GET /home` runs 39 queries and
  `GET /driver/home` 74 (the driver's include an N+1 in `LinkedDay` per day of `laterThisWeek`). Both aggregates
  predate the brief and are rewritten by BC-14 / D-01 / P-33 in step 5. `aggregateQueryBudget()` holds them at
  today's counts (a ratchet: any new query fails CI) and every other aggregate at 12. Step 5 must bring both under
  12 and delete the two exceptions.
- **Local test environment.** The owner's local `.env` sets `RAFEEQ_RATE_LIMITS=off` and `RAFEEQ_DEV_OTP_CODE`,
  which leak into `php artisan test` (phpunit.xml does not override them) and fail 7 auth tests on any branch. CI
  uses `.env.example` and is not affected. The suite was run with `RAFEEQ_RATE_LIMITS=on RAFEEQ_DEV_OTP_CODE=`.

### Left for later steps

- A-01 `card` on `GET /seat-requests`, `/bookings`, seat offers, change proposals and Activity rows (with P-16,
  P-35, A-07); the `stack` of P-20; `watching`, `recentSearches` on `/home` (P-03, P-08).
- `dedupeKey`s for the existing producers as each is rebuilt; routing the remaining direct side effects through the
  outbox when their items are rebuilt (fees, reliability events, seat fan-out under an undo window: D-14, D-15,
  D-18, D-29).
- More undoable actions: accept (D-15), suggest (D-16), swap (D-18), cancel a day (D-29), passenger snackbars.
- `card.updated` from the remaining Actions and sweeps as their items are rebuilt (each Action ends with one
  `CardChanges::flush()`).
- ETag on `/rides/overview` and `/driver/drives` when they exist (step 5).
- `COMMUTE_NOT_PAUSABLE`, pause from a date, `paused_riders` (D-29, step 4); `awaiting_verification` publishing
  (D-05, step 2).
- Settings listed in the README for later items (attendance, booking deadlines, swaps, …) are added with their
  items; only phase-1 keys exist now. The six new settings groups are registered; empty ones are hidden by the
  dashboard until they have keys.
- Deploy: Redis (two instances), Horizon service, `.env` keys, see `DEPLOYMENT.md` §6. Not done on any server.

## Phase 2 · Setup and asking

Branch `feat/new-design`. Built 2026-11-29. An earlier attempt committed D-03 (`b39972a`) and D-31 (`3975741`)
and left D-05 uncommitted; both commits were reviewed against the brief and kept, D-05 was finished.

### Status per item

| Item | Status | Where | Proof (tests) |
|---|---|---|---|
| D-03 fee formula | **Done** (re-pricing live trips is step 4, BC-15) | `SeatPriceQuote::split`, `SeatPricing`, `GET /commutes/{id}/price` adds `keepPiastres`, `feePiastres`, `commission` | `SeatPricingTest`, `ScheduledTripGenerationTest` |
| D-05 one setup | **Done** | `SetUpCommuteAction`, `FirstTrips`, `PublishCommuteOfferAction` (both directions in one transaction, routes fetched first; `awaiting_verification` before verification), `DriverVerified` event + queued `PublishAwaitingCommutes` listener; `POST /commutes/{id}/return` and `COMMUTE_RETURN_EXISTS` removed | `OneSetupTest`, `ReturnTripsTest`, `DemoDataRefreshTest` |
| D-31 ride rules | **Done** | `RideRules`, `AccountRideRules`, `GET/PUT /account/ride-rules`, `ride_rules_changed` | `RideRulesTest` |
| P-14 / BC-1 deadlines | **Done** | `AnswerDeadline` (pure), `FirstRideDay`, `ExpireSeatRequestsAction` (row by row, `SKIP LOCKED`, `canTransitionTo`), `RideAlternatives`, `POST /testing/seat-requests/{id}/expire-now` | `AnswerDeadlineRulesTest` (DST both ways), `AnswerDeadlineTest` |
| P-10 both ways | **Done** | `RequestSeatAction` (`withReturn`), `RequestGroup`, `ApproveSeatRequestGroupAction`, group approve/reject routes | `AskBothWaysTest` |
| P-15 | **Done** | `RespondToSeatRequestAction::withdraw` ends both legs | `AskBothWaysTest` |
| P-16 seen | **Done** | `POST /seat-requests/{id}/seen`, `MarkSeatRequestSeenAction`, unseen answers on `/home` | `HomeCardTest` |
| P-17 / D-14 decline reason | **Done** | `DeclineReason`, `reasonCode` required, `declineReason`, `alternatives` on the detail, Undo | `AskBothWaysTest`, `UndoTest` |
| P-18 / D-16 / BC-10 suggest a pickup | **Done** | `CounterofferAction` (`allowKeep`, Undo, group, `keep`), `RevertSeatRequestCounterofferAction`, `seat_counteroffer_answered` replaces the accepted/declined pushes | `AskBothWaysTest`, `CounterofferTest` |
| P-12 / D-17 auto-book | **Done** | `AutoBook`, `AutoBookSuggestion`, `PATCH /commutes/{id}/auto-book`, `rider_auto_booked` | `RequestFitTest` |
| D-12 / D-13 request card | **Done** | `RequestFit`, `SuggestedStop` (pure `choose`), `fit_level` + `suggested_stop` stored at request, `?sort=best` | `RequestFitTest` (a test per suggested-stop rule) |
| D-15 accept | **Done** | Undo (`RevertSeatRequestApproveAction`), `firstRide`, `skippedDays[].waitlisted`, `otherLegs` | `AskBothWaysTest` |
| D-19 Answered | **Done** | `DriverInbox::counts`, 30-day window | `RequestFitTest` |
| P-09 trip page | **Done, over the query budget** (see Deviations) | `TripPage`, `PassengerCommuteResource` | `TripPageTest`, `MatchGapsTest` |
| P-11 return options | **Done** | `ReturnOptions` (cached 5 min per geohash-6 pair and date), detail endpoints only | `AskBothWaysTest` |
| P-13 pickup preview | **Done** | `PickupPreviewController::driverStops` | `PickupPreviewTest` |
| P-20 stack | **Done** | `HomePriority::stack` | `HomeCardTest` |
| A-09 / BC-8 ratings | **Done** (side session, cherry-picked) | `RatingTagValue`, `RatingSubject`, `RatingSummary`, `ReviewDate`, `GET /ratings/tags`, `rating_received`, Terms/Privacy migration | `RatingSummaryAndTagsTest`, `ReviewTermsTest`, `PublicReviewsTest` |
| A-01 cards | **Done** on seat requests, seat offers, change proposals | `SeatRequestResource`, `SeatOfferResource`, `ChangeProposalResource` | `HomeCardTest`, resource tests |
| P-19 seat offers, D-18 waiting list, BC-6 | **Done** (built in a side session, cherry-picked) | `WaitingList`, `waitlist_entries`, weekly offers, swap head start, `swaps:widen-offers`, `swaps:apply-due`, swaps, `replacement-offer` removed | `SeatOffersToEveryoneTest`, `WaitingListByDayTest`, `DriverWaitingListTest`, `SwapTest` |

### Decisions taken where the brief was unclear

1. **Fit (D-12, D-13, P-12, D-17) has one definition:** `fits` when her pickup is within 50 m of one of his stops
   (origin or pickup) and her drop-off within 50 m of his drop-off stop or destination; otherwise `costs`. It is
   computed once when she asks (no routing call) and stored as `seat_requests.fit_level`, so the push, `?sort=best`
   and auto-book agree. The card's `addedMinutes`, `projectedArrivalLocal` and `lateMinutes` come from the existing
   `impact` (PENDING rows).
2. **Suggested stop rule 3** ("stops that make her miss her own time") is read as "a stop after her drop-off on his
   route". Candidates are his origin and pickup stops; the stop she already asked at is excluded (her button would
   be pointless). Stored at request time; recomputing when his stops change is left to the change-proposal rework
   (step 4), the only way stops change on a live trip.
3. **Deadlines:** the first ride day is found among already generated `scheduled_trips` (40 ahead); with none,
   24 h. A suggested pickup sent under 30 min before the pickup gives her until the pickup itself (no refusal).
   `answerBy`/`answerByLocal` replace `expiresAt` on seat requests. `ended_at` is stamped by the model whenever a
   request reaches a terminal status; a status change also clears `seen_at`, and `WAITLISTED` clears `expires_at`.
4. **Alternatives** (`seat_request_expired`, decline): other active, open, running trips in the same direction whose
   bounding box holds both her points, departing within ±60 min on that date. One indexed query.
5. **Both ways (P-10):** the return leg reuses her points reversed (raw coordinates; suggestion ids belong to the
   going trip) and the going leg's deadline. A grouped leg answered alone gives `409 SEAT_REQUEST_GROUPED` (a new
   code, not in the README list). The response to the request is the going leg with `returnLeg`.
6. **Pushes once per group** use the group id in the `dedupeKey`, so the second leg's push is dropped by the outbox.
7. **Undo of an accept (D-15)** deletes the bookings, gives the seats back, deletes waiting-list copies made in the
   call, restores the member row and the request, and rebuilds the itinerary. A group created by that accept is kept
   (it holds only the driver). Kinds other pending requests were moved to by the accept are not moved back.
8. **`seat_counteroffer_answered`** replaces both `seat_counteroffer_accepted` and `seat_counteroffer_declined`
   (one push type, `data.choice`, a wording per choice).
9. **Auto-book suggestion "once per trip":** earned at the second fitting driver accept (`auto_book_offered_at`),
   shown in `meta.autoBookSuggestion` until he answers `PATCH /commutes/{id}/auto-book` either way
   (`auto_book_answered_at`); GETs never write. A fitting request on a full one-ride day goes straight to `WAITLISTED`.
10. **Trip page:** `rules` is now the chip list (breaking); `instantBook` is the per-passenger rider rule plus the
    driver's switch (the fit itself depends on the pickup she picks); `pickup` takes `?pickupId=` and
    `?originLat/originLng` and uses the walk estimate (no queued real-walk fetch yet). `isNew` = joined within 60 days.
11. **D-05:** the `driver_verified` listener is queued (`afterCommit`); publishing computes both routes before one
    transaction, and a refused way back rolls back the going trip too.
12. **Answered tab window** applies to `APPROVED`, `REJECTED`, `EXPIRED`, `COUNTEROFFERED` by `updated_at`.
13. Waiting-list and ratings decisions are in the side sessions' reports, summarised: per-weekday
    `waitlist_entries` (no position), weekly offers take every open date of that weekday, swaps are applied by
    `swaps:apply-due` 16 h before the first ride they touch; review `relativeDate` uses Cairo weeks starting Saturday,
    `GET /ratings/about-me` takes `?subject=`, and the Terms/Privacy paragraph is appended only to pages that exist.

### Deviations

- **P-09 query budget:** the brief asks ≤ 3 queries (Detail class ≤ 8). The endpoint already ran ~33 before this step;
  it now runs ≤ 40 (ratchet in `aggregateQueryBudget('/commutes/{id}/public')`). The 60 s per-trip cache is not
  built; it belongs with the step-5 aggregate rewrite.
- **P-11 "others only" case** is tested as "no ride back from this driver" (count 0); a second-driver supply fixture
  was not added.
- **`rider.photoUrl`** is always `null` until passenger photos (P-37, step 5).
- The settings for this step's items are in the catalogue (`booking.*`, `commute.first_trip_min_hours`,
  `commute.suggest_max_walk_minutes`); the swap settings came with the waiting-list work.

### Left for later steps

- Re-pricing live trips on the BC-15 start date (step 4).
- Recomputing `suggested_stop` when a live trip's stops change (P-31, step 4).
- Resume head starts from `paused_riders` (D-29, step 4); `driver_resume` offer source kept.
- P-09 caching and the query budget (step 5, with `/home` and `/driver/home`).
- BC-8 on servers: if `terms`/`privacy` pages don't exist yet, staff must add the reviews paragraph when writing them.
  `Rafeeq-business` `CURRENT_STATE.md` still says ratings are anonymous.

## Phase 3 · Ride day and cash

Branch `feat/new-design`. Built 2026-11-29. One migration (`2026_11_30_100000_add_ride_day_fields`, reversible).

### Status per item

| Item | Status | Where | Proof (tests) |
|---|---|---|---|
| P-21 Home ride-day fields | **Done** | `HomeJourney::driverStartLocal`, `pickup.walkMinutes` (walk estimate from her request origin), `live.comingFromLabel` | `LiveRideTest` |
| P-22 evening check | **Done** | `bookings.attendance_answer` · `evening_check_sent_at`, `EveningCheckAction`, `attendance:evening-check` (every 15 min), `POST /bookings/{id}/attendance`, `POST /bookings/{id}/skip` (both `idempotent`) | `EveningCheckTest` |
| P-23 leave now | **Done** | `LeaveNowReminders::riders` in `trips:send-reminders`, `leave_now_sent_at` | `DriveDayTest` |
| P-24 live screens | **Done** | `amountToPayPiastres` (price + fee line + owed), `owedRidesPiastres`, `live.comingFromLabel` | `CashAndUnpaidRidesTest`, `LiveRideTest` |
| P-25 / D-26 end early | **Done** | `safe_stops` (Geo), `NextSafeStop`, `GET /bookings/{id}/end-early-preview`, `passenger_ended_early` carries the safe stop, price, `navigateUrl`, no reason | `LiveRideTest` |
| P-26 arrived | **Done** | `arrivedAt(Local)`, `arrivalDeltaMinutes`, `KeepRiding` (detail only) | `LiveRideTest` |
| P-27 / D-23 running late | **Done** | `scheduled_trips.running_late_minutes`, `DeclareRunningLateAction`, `RunningLate`, preview + post, `runningLate` on the booking, free cancel → `EXITED_DUE_TO_DRIVER_DELAY` (`driver_running_late`) with the driver-late fee and no per-rider event | `DriveDayTest` |
| P-28 cancel preview | **Done** | `PassengerFees::cancelTerms` (`freeUntil(Local)`, `percent`, `next`) | `LiveRideTest` |
| P-29 missed pickup | **Done** | `noShow.driverArrivedAt(Local)`, `waitedMinutes`, `ordinal`; `NoShowDisputeReason` + `note` (`attendance.dispute_passenger_note`); decision push exists | `LiveRideTest`, `AttendanceTest`, `NoShowDisputeAndReportCallsTest` |
| P-41 unpaid ride | **Done** | `unpaid_rides`, `UnpaidRideStatus`, `OwedRides`, `ReportUnpaidRideAction`, `DisputeUnpaidRideAction` (via the existing debt-entry appeal), `DecideUnpaidRideAction` (dashboard Payments + testing call), `MoveDueUnpaidRidesAction` (in `payments:sweep-debts`), ledger type `unpaid_ride`, reliability kind `driver_false_unpaid_report` | `CashAndUnpaidRidesTest` |
| D-20 evening summary + leave reminder | **Done** | `drive_tomorrow` at 22:00 (`drive_tomorrow_sent_at`), `leave_now_driver` (`leave_reminder_sent_at`); `trip_starts_soon` no longer goes to the driver | `EveningCheckTest`, `DriveDayTest` |
| D-21 plan | **Done** | `TripPlan` (cached `trip-plan:{id}:{plan_version}:{itinerary_version}`), `TripPlanResource`, `GET /driver/trips/{trip}/plan` | `DriveDayTest` |
| D-22 live/pickup | **Done** | `POST /trips/{trip}/wait-timers/{booking}/extend`, `GET /trips/{trip}` adds `stops[].done`, `nextStop.etaMinutes`, `graceEndsAt(Local)` (`DriveView`) | `WaitTimerTest` |
| D-24 can't come | **Done** | skip / cancel bumps the itinerary and the plan; `rider_cant_come_today` on the ride day | `DriveDayTest`, `EveningCheckTest` |
| D-25 GPS drop-off, one End drive | **Done** | `DropoffGeofence` inside `RecordTripLocationAction` (one query per batch), End drive leaves on-board riders open, `CloseOpenDropOffsAction` in `trips:auto-finish` | `LiveRideTest` |
| D-27 cash and unpaid | **Done** | `bookings.cash_status`, `TickCashAction`, `CashSummary`, `POST /trips/{trip}/cash`, `POST /bookings/{booking}/unpaid-report`; one-tap rating exists | `CashAndUnpaidRidesTest` |
| P-25 safe stops on the dashboard | **Done** | Configuration → Safe stops (`/admin/safe-stops`, `SafeStops` Livewire page, `settings.manage`): list with search, add, edit, switch off, delete; writes through `ManageSafeStopAction`, audited as `safe_stop.create` · `update` · `delete`; lat/lng range and an existing `place_id` are validated (no other page checks a service area) | `Admin/SafeStopsTest` |
| A-05 Live Activity | **Done** | `live_activities`, `LiveActivitySender` (FCM `apns.live_activity_token` / Android data, log in dev), `LiveActivities` throttle, `RefreshLiveActivities` job; register/end endpoints; ends on drop-off, cancel, no-show, end early, exit, completion | `LiveRideTest` |
| A-06 quick replies | **Done** | `QuickReplies`, `lang/*/quick_replies.php`, `GET /chat/quick-replies`, `quickReplyKey` on messages | `LiveRideTest` |
| BC-16 plate on the ride day | **Done** | `PlateDay` (also `/testing/clock/plate-day`), `vehicle.plateShownFrom` | `HomeScreenTest`, `LiveRideTest` |
| BC-17 (this step's rows) | **Done** | group attendance routes, model, table and `GROUP_ATTENDANCE_NOT_DECLARABLE` removed; driver `trip_starts_soon` removed | `OpenApiDocumentTest`, `MobileApiGuideTest` |
| Settings, errors, testing calls | **Done** | the step-3 keys of the README list; errors `WAIT_ALREADY_EXTENDED`, `RUNNING_LATE_CAP`, `RUNNING_LATE_TOO_LATE`, `UNPAID_REPORT_NOT_ALLOWED`; `/testing/attendance/evening-check/run`, `/testing/trips/{trip}/leave-reminders/run`, `/testing/clock/plate-day`, `/testing/debt/entries/{entry}/appeal/decide` | `SettingsTest`, `OpenApiDocumentTest` |

### Decisions taken where the brief was unclear

1. **The evening answer lives on the booking** (`attendance_answer`: `coming` · `away`), not in a group table: one-ride
   bookings have no group, and the answer is about that day's seat. `away` is only set by Skip, which cancels the day.
2. **Running late adds up.** "A second call replaces the first" is read as: riders get the new time and it stays one
   late drive. The minutes add to a total capped at 30 (otherwise the cap could never be reached with 5/10/15). The one
   `driver_late` event gets cause `late_declared`; an automatic one already recorded for the drive is relabelled, and
   the sweep records none after a declaration. A rider's free cancel records no extra event but charges the existing
   driver-late fee (25 %).
3. **Unpaid rides are their own table**, not ledger rows: ledger entries are append-only and a report has a dispute
   state. They enter the ledger (`unpaid_ride`) only when they become a debt to YuGo after 14 days with no ride with
   that driver; the driver is credited at that moment (YuGo carries the collection risk). Commission is never charged
   again: it accrued at drop-off.
4. **Owed rides attach to her next confirmed ride with that driver departing before `settle_by`**; `OwedRides::refresh`
   runs on report, appeal, decision, cash tick, booking creation and cancel. An unpaid tick on the ride that carried
   them puts them back to open.
5. **`plateNumber` needs a confirmed booking and 00:00 Cairo on `trip_date`**; a completed booking no longer shows it.
6. **End drive leaves on-board riders open**; since location ingest stops with the session, a sweep closes them after
   `trip.open_dropoff_close_hours` (2, a new setting not in the README list) as if dropped at the end.
7. **Leave-now walk** uses the request origin (P-04 saved Home is step 5). Leave-now for the driver uses the cached
   traffic leave-by when present, else the departure plus running late; the sweep never calls a provider.
8. **`*Local` fields keep the guide's `Y-m-d H:i:s` format** (the brief's examples show `07:05`).
9. **Plan money:** `keepPiastres` = his share of the seats + owed rides (the brief's 27 200 example does not add up
   either way). `traffic` is `heavy` only when the cached leave-by is earlier than the departure.
10. **Quick replies** are rendered in the recipient's language when sent and stored as text with the key; the sender
    sees the same stored text.
11. **Live Activity throttle** applies the 15 s minimum to every update except the end; the first update after
    registering is always sent (phase changes from nothing).
12. **`trip.driver_starting_soon_minutes` default is now 15** (the brief's list), which also moves the driver home's
    `starting_soon` phase to 15 minutes.
13. **Dispute reason** is a code; the note is required with `something_else` and 5–255 characters.

### Deviations

- `/home` query ratchet unchanged at 39 (the trip's bookings for attendance counts cost one query, recovered by reusing
  the loaded attendance row).
- Commits are coarser than one per item: the items share the migration, the plan read model and the routes file.

### Left for later steps

- Saved Home as the leave-now walk origin (P-04, step 5).
- A-07 `target.card` for the new push types (step 5); A-08 groups for them (`evening_before`, `ride_day`, `drive_day`
  are listed in the README; categories are set today).
- Pause/delete interplay with running late and owed rides (step 4).

## Phase 4 · Changing plans and money

Branch `feat/new-design`. Built 2026-11-29 → 2026-11-30, commits `0baa575` … `23391b3`. Migrations:
`2026_12_01_100000_rework_change_proposals_and_group_leave`, `2026_12_01_200000_create_fee_payment_methods`,
`2026_12_01_210000_create_driver_earnings_daily_table`, plus the pause/delete/outbox-effect migrations of `0baa575`
and `a711e0a` (all reversible). Full suite: 3732 passed (MySQL, `RAFEEQ_RATE_LIMITS=on RAFEEQ_DEV_OTP_CODE=`).

### Status per item

| Item | Status | Where | Proof (tests) |
|---|---|---|---|
| Outbox effects (fees and reliability events wait for the undo window) | **Done** | `Effects::record`, `ChargeDriverFeeEffect`, `RecordReliabilityEventEffect`, `FinishCommuteDeletionAction` (`AppliesEffect`) | `OutboxPipelineTest`, `CancelDayTest`, `DeleteTest` |
| P-30 stop riding | **Done** | `GET /groups/{group}/leave-preview`, `POST /groups/{group}/leave {lastRideDate, reasonCode}`, `LeaveGroupAction`, `GroupLeaveReason`, `FinaliseLeavesAction`; the group notice period is gone | `GroupLeaveTest` |
| P-31 / BC-3 time change from a date | **Done** | `ChangeProposalRider` (`answer_by`, `response`), `ChangeAnswerDeadline`, `ChangeImpact`, `ChangeTerms`, `CloseChangeAnswersAction`, `ApplyChangeProposalAction`, `proposals:remind-and-close`; revise, `version`, `scope`, `TERMS_CHANGED`, `waitlist_cleared_by_change`, `change_proposal_*` pushes removed | `ChangeProposalTest`, `ChangeAnswerDeadlineTest` |
| P-31 recompute `suggested_stop` when stops change | **Done** | `ApplyChangeProposalAction` re-runs the suggestion for pending and countered requests | `ChangeProposalTest` › suggests stops again |
| P-32 what the passenger sees | **Done, except `seat_moved`** | booking `card`, `displacementReason`, `pausedFrom`, `lastRideBeforePause`, `stillYours`, `alternatives`; pushes `seat_swapped_out`, `commute_pausing`, `commute_pause_cancelled`, `commute_resumed_seat_back`, `commute_deleted_seat_cancelled`, `vehicle_changing` | `ChangedRideTest`, `PauseTest`, `DeleteTest`, `VehicleChangeTest`, `CardStateResolversTest` |
| P-40 passenger payments | **Done** | `PassengerMonth`, `DebtSideResource` (`owedNowPiastres`, `owedOn`, `thisMonth[]`, `limits`) | `PassengerPaymentsTest` |
| D-28 Drives tab | **Done** | `DriverDrives`, `GET /driver/drives`, `/driver/drives/today`, `/driver/drives/week?from=`; ETag; ≤ 12 queries | `DrivesTabTest`, `AggregateBudgetTest` |
| D-29 cancel a day | **Done** | `GET /commutes/{id}/upcoming-days`, `…/days/{date}/cancel-preview`, `…/cancel` per leg, Undo | `CancelDayTest` |
| D-29 / BC-4 pause | **Done** | `SchedulePauseAction`, `ApplyPauseAction` (`commutes:apply-pauses`), `ResumeCommuteAction`, `PausePlan`, `paused_riders`, `pause-preview`, `COMMUTE_NOT_PAUSABLE`, `/testing/commutes/{id}/pause/apply-now`; `CommutePaused->rejoinsWaitlist()` is `false` | `PauseTest` |
| D-29 / BC-5 delete | **Done** | `DeleteCommuteAction`, `DeletePlan`, `FinishCommuteDeletionAction`, `delete-preview`, `COMMUTE_LIVE`, Undo; `archive()` no longer charges the old 16 h fee | `DeleteTest` |
| D-29 with ride day (running late, owed rides) | **Done** | `ScheduledTrip::stillToDrive()` (used by `DeletePlan`, `PausePlan`, displacement and archive); `CancelBookingAction` and `ApplyDueSwapsAction` move owed rides off a freed booking | `RideDayInterplayTest`, `SwapTest` › moves an owed ride |
| D-29 change proposal preview and send | **Done** | `GET /driver/commutes/{id}/change-proposals/preview`, `riders[]` with `response`, `respondedAt`, `lastRideDate` | `ChangeProposalTest` |
| D-30 / payment methods | **Done** | `fee_payment_methods` (Money → Payment methods page, `ManageFeePaymentMethodAction`, audited), `FeePaymentMethods`, `PaymentReference`, `DriverFeeWeek`, `DebtStatements`, `DebtPaymentRejectReason`, `paymentMethodId` on payments; `intake = paused_for_fee` after an unpaid Friday | `YugoFeeTest`, `DebtCycleTest`, `Admin/PaymentsTest` |
| D-32 earnings | **Done** | `driver_earnings_daily`, `RebuildEarningsDay` job, `earnings:rebuild-day`, `EarningsMonth`, `GET /driver/earnings?month=` | `EarningsTest` |
| BC-7 car change keeps bookings | **Done (this step's part)** | activation keeps every booking and sends `vehicle_changing`; fewer seats than a booked day → `409 CAR_CHANGE_DROPS_RIDERS` | `VehicleChangeTest` |
| BC-15 re-pricing | **Done** | `RepriceFutureTripsAction` queued when staff change the commission settings; nightly `pricing:reprice-future-trips` backstop | `CommissionRepricingTest` |
| BC-17 (this step's rows) | **Done** | removed: `cancel-preview?action=`, `/trips/{trip}/cancel-preview` and `/cancel`, the driver's one-rider cancel and preview, `PATCH /driver/change-proposals/{id}`, `/driver/vehicles/replace-preview`, `POST|DELETE /testing/commutes/{id}/pause`, `/testing/change-proposals/{id}/expire`, `TERMS_CHANGED`, `waitlist_cleared_by_change`, `removed_from_commute` | `CancelDayTest` (routes), `ChangeProposalTest` (routes), `OpenApiDocumentTest`, `MobileApiGuideTest` |
| One `CardChanges::flush()` per Action | **Done** | `CardChanges::batch()` wraps delete, pause, day cancel, change apply, leave and displacement; nested flushes merge into one | `RideDayInterplayTest` › bumps each rider once |
| `dedupeKey` on rebuilt producers | **Done** | every `Notifier::send` in the step-4 files has one, including booking cancel, displacement, platform day cancel and fee notices | full suite |
| Settings | **Done** | `commute.change_notice_days`, `commute.change_reminder_hours`, `fees.driver_delete_free_hours`, `…_partial_percent`, `…_late_hours`, `…_late_percent` | `SettingsTest` |

### Decisions taken where the brief was unclear

1. **`seat_moved` waits for D-36 (step 5).** The only way a rider moves weekday is the D-36 seat plan
   (`GET /driver/vehicles/{id}/seat-plan`, `activate { moves }`, `POST /bookings/{id}/seat-move/decline`,
   `commute_vehicle_schedule`). Step 4 keeps the owner's rule without it: activation keeps every booking, and a
   car with fewer seats than a booked day holds is refused with `409 CAR_CHANGE_DROPS_RIDERS`.
2. **A running-late drive is still to come.** A drive whose scheduled time has passed but whose declared late time
   is ahead counts as the delete's next drive and as a drive of a pause from that day. Notice is measured from the
   scheduled time, so it is always the top tier; running late never buys notice. A drive past its time with no
   declaration is left to the ride-day sweeps, as before.
3. **Owed rides on a freed booking** move to her next ride with that driver (or stay open until `settle_by`, then
   become a debt to YuGo as in P-41). The freed booking's `owed_rides_piastres` is zeroed so its detail never asks
   for money.
4. **Pause reliability:** one event for the whole pause (cause `pause`), only when there is a fee, not one per rider.
5. **BC-15 "start date" (Q-D4)** is the moment staff change `pricing.commission_rate_percent` or
   `pricing.min_commission_piastres`; the change queues the re-pricing and a nightly sweep catches any day missed.
   Confirmed bookings keep their seat price and only re-split fee and share.
6. **D-32 rollup source:** the `payments` rows (share at drop-off) and `unpaid_rides` (minus a reported ride unless
   overturned, plus a collected or credited one), by Cairo day. These are this codebase's ledger for a driver's own
   money; `debt_entries` hold only what is owed to YuGo.
7. **Transfer fee (D-30, Q-D6):** no `feePiastres` on a method. Staff confirm screenshots by hand; a payment short
   only by a provider's fee is confirmed, not refused with `amount_short`.
8. **P-40 `thisMonth[].status`** adds `on_hold` (an unpaid ride she disputed with "I paid", P-41) to the brief's four.
9. **`removed_from_commute`** is deleted with the one-rider driver cancel it served (BC-17).
10. **Card batching** is a static scope (`CardChanges::batch`) rather than a collector passed through every Action:
    nested Actions (`CancelBookingAction` inside a delete) keep their own `flush()` and it merges into the outer one.
    The batch sits inside `Undo::run` where there is one, so undo still deletes the card rows.

### Deviations

- Commits are per item but the cherry-picked branches were built in parallel; their guide rows were merged by hand
  and the endpoint count fixed after.
- `/home` and `/driver/home` ratchets unchanged (39 and 74). `/driver/drives` is a new aggregate at ≤ 12.

### Left for later steps

- `seat_moved`, the seat plan, moves and `commute_vehicle_schedule` (D-36, step 5).
- A-07 `target.card` for the step-4 push types; A-08 groups for `riders_answers` and `yugo_fee` types (step 5).
- D-28 `ridersNeedTrip` is an empty section until D-43 (step 5).
- Remember the driver's last payment method and list it first (open question in the payment-methods note).

## Phase 5 · Profile, home and discovery

Branch `feat/new-design`. Built 2026-11-29 → 2026-12-02, commits `45cf70e` … `45569fd` (from `ab1a0d8`). New
migrations under `2026_12_02_*` (places, recent searches, notification groups, profile photo, phone change, paper
reminder stage, appeal reason code, `commute_vehicle_schedule` + `seat_moves`, `demand_trips` + commute sources,
support chat, rejection codes, `demand_points`), all reversible. Review fixes (2026-11-29, `392527a` … `81e3593`)
add `2026_12_03_*` (one match score per search and day, read and corrected values on papers), reversible. Full suite
after them: 3859 passed, 0 failed (MySQL, `RAFEEQ_RATE_LIMITS=on RAFEEQ_DEV_OTP_CODE=`).

**Query budgets (BC-14, 0.4):** `/home` 11 queries, `/driver/home` 11, `/commutes/{id}/public` 6
(were 39, 74 and about 40). The exceptions in `aggregateQueryBudget()` are gone: every aggregate is held to 12 and
the trip page to 8 (`AggregateBudgetTest`, `TripPageTest`). New aggregates (`/rides/overview`, `/driver/drives`,
`/driver/profile`, `/account/stats`) are within 12 and send ETags.

### Status per item

| Item | Status | Where | Proof (tests) |
|---|---|---|---|
| BC-13 notification groups | **Done** | `NotificationGroup`, `NotificationType::group()`, preferences by `group_key`, `NOTIFICATION_GROUP_LOCKED` | `NotificationsTest`, `ActivityTargetsTest` |
| BC-14 / 0.4 budgets | **Done** | `PassengerHome`, `DriverHome`, `CommuteSnapshot`, `TripPageSnapshot`, `PersonSnapshot`, `DriverChecklist::cachedSummary` | `AggregateBudgetTest`, `TripPageTest` |
| P-09 per-trip cache | **Done** | `TripPageSnapshot` (60 s, model-event invalidation) | `TripPageTest` |
| A-07 Activity targets | **Done** | `NotificationTargets`, `target {kind, id, card}` on every type | `ActivityTargetsTest` |
| A-08 groups for every push type | **Done** | every `NotificationType` has a group | `ActivityTargetsTest`, `NotificationsTest` |
| A-10 support chat | **Done** | `app/Domains/SupportChat` (from `main`), `GET /support/chat`, `POST /support/chat/messages` (`body`, `image`, `context`), `POST /support/chat/read`, `expectedReplyMinutes`, `support_reply`, Reverb `support.message`; dashboard **Support chat** page | `SupportChatTest` |
| P-01 Home | **Done** | `PassengerHome` | `HomeScreenTest`, `HomeJourneyStatesTest`, `AggregateBudgetTest` |
| P-02 popular places | **Done** | `PopularPlaces` | `PopularPlacesTest` |
| P-03 recent searches, counts | **Done** | `RecentSearches`, `SearchCounts`, `SupplyVersion` | `RecentSearchCountsTest`, `RecentSearchTest` |
| P-04 saved places, leave-now walk | **Done** | `UserPlace` CRUD, `PLACE_KIND_TAKEN`, `WalkOrigin` | `SavedPlacesTest` |
| P-05 / P-05b / Q-2 some dates | **Done** | `dates[]`, `TOO_MANY_DATES`, seat request with `dates` | `SearchCardsTest`, `SomeDatesRequestTest` |
| P-06 result fit, live preview | **Done** | `SearchFit`, `GET /search/commutes/preview`, `SearchOfferGraph`; `GET /search/commutes` runs the same queries for 1 and 10 results, at most 12 | `SearchCardsTest`, `SearchQueryBudgetTest` |
| P-07 nearest alternative | **Done** | `NearestAlternative` | `SearchCardsTest` |
| P-08 idempotent watches | **Done** | demand `state`/`ended_at`, ride → watch, `match_found` with criteria | `CommuteDemandTest`, `CommuteDemandGapsTest` |
| P-33 Rides tab | **Done** | `RidesOverview`, `GET /rides/overview`, ETag | `RidesOverviewTest` |
| P-34 past outcomes | **Done** | `PastOutcome` | `RidesOverviewTest` |
| P-35 Activity | **Done** | inbox always written; `seat_request_sent` inbox-only | `NotificationsTest` |
| P-36 profile in one payload | **Done** | `PassengerProfile`, ETag | `ProfileTest` |
| P-37 / D-34 profile photo | **Done** | `/account/photo`, staff check on **Profile photos** | `ProfileTest` |
| P-38 record | **Done** | `/account/record` | `ProfileTest` |
| P-39 / D-38 ratings | **Exists** | `GET /ratings/about-me` with `meta.summary`, driver tags incl. `quiet` (A-09, step 2) | existing rating tests |
| P-42 / D-41 notification settings | **Done** | groups (BC-13) | `NotificationsTest` |
| P-44 / D-40 help | **Done** | `GET /content/{key}` (exists) plus the support chat (A-10) | `SupportChatTest` |
| P-43 phone change, locked fields | **Done** | `PhoneChange`, `ChangePhoneAction`, `PHONE_TAKEN`, `FIELD_LOCKED` | `ProfileTest` |
| Q-9 no email | **Done** | email removed from the account; organization proof keeps no address | `ProfileTest` |
| D-01 Driver Home | **Done** | `upNext.details`, `tripsRidersNeedCount`, `commission`, `isVerified`, `ridersNearYou`, badges | `DriverHomeGapsTest`, `TripsRidersNeedTest`, `AggregateBudgetTest` |
| D-02 "Where do you drive" | **Done** | From = saved Home (`GET /me/places`); `tripsRidersNeedCount` | `TripsRidersNeedTest` |
| D-04 road pickups | **Done** | `demand_points`, `RefreshDemandPoints` (unique 60 s, on demand change), `RoadPickups`, `GET /commutes/{id}/road-pickups` | `RoadPickupsTest` (≤ 6 detour calls, counting engine) |
| D-05 verify only | **Checked** | trips `awaiting_verification` go live on `driver_verified` | `OneSetupTest` green |
| D-06 drafts | **Done** | `stepsDone`/`stepsTotal` and `missing[]` on `GET /commutes`; start over = `DELETE` with `meta.undo`; the server fills the new draft from saved Home and Work (`PrefillDraftRouteAction`) | `CreateCommuteGapsTest` |
| D-07 four items | **Done** | `groups[]` on `GET /driver/verification`; all four car photos are required to submit and count as the fourth item; `completed`/`of` count the four items; auto-submit on the last missing item | `VerificationGroupsTest`, `DriverApplicationAutoSubmitTest` |
| D-08 papers | **Dropped by the owner; typed details kept** (2026-11-29) | `expiresAt` on both uploads and `make`, `model`, `colour`, `seats`, `plate` on the car licence (`PaperDetails`, encrypted `details`), `DOCUMENT_EXPIRED`, reviewer corrections on the dashboard, `seatsOnLicence`/`seatsOffered`, `ApproveCarLicenceAction` | `PaperDetailsTest` |
| D-09 why refused | **Done** | `rejection_code`/`rejection_side`, `RejectionCode`, `rejection {reason, reasonCode, side, canRetake, talkToUs}`; dashboard pickers | `VerificationGroupsTest` |
| D-10 demand count | **Done** | `demandCount` on road demand and the checking card | `TripsRidersNeedTest` |
| D-11 road demand | **Done** | `RoadDemand`, `GET /commutes/{id}/road-demand` | `TripsRidersNeedTest` |
| D-28 `ridersNeedTrip`, draft `missing[]` | **Done** | `DriverDrives` | `DrivesTabTest`, `TripsRidersNeedTest` |
| D-33 driver profile | **Done** | `GET /driver/profile`, ETag | `DriverProfileTest` |
| D-35 papers | **Done** | `GET /driver/vehicles/{id}` with `papers[]`, `DriverPapers`, reminders at 30 and 7 days, `paper_renewed` | `DriverProfileTest` |
| D-36 change car without dropping anyone | **Done** | `SeatPlan`, `GET /driver/vehicles/{id}/seat-plan`, `activate {moves, keepOldCar}`, `seat_moved`, `POST /bookings/{id}/seat-move/decline`, `commute_vehicle_schedule`, `CarOnDay` | `SeatPlanTest`, `VehicleChangeTest` |
| D-37 reliability | **Done** | `ReliabilityCounts`, weight `full`/`light`, appeal `reasonCode`, `answerBy` | `DriverProfileTest` |
| D-42 → D-45 trips riders need | **Done** | `demand_trips`, `BuildDemandTripsAction` (`demand:build-trips` every 10 min), `TripsRidersNeed`, list/detail/draft, `TellRidersTripIsLive` | `TripsRidersNeedTest` |
| D-46 near-you inbox | **Done** | `trip_riders_need_near_you` (inbox only) | `TripsRidersNeedTest` |
| Last payment method first | **Done** | `FeePaymentMethods::forDebt` orders by the last `debt_payments.payment_method_id`, `lastUsed` | `YugoFeeTest` |
| ETags on `/rides/overview`, `/driver/drives` | **Done** | `etag.aggregate` | `RidesOverviewTest`, `DrivesTabTest` |

### Decisions taken where the brief was unclear

1. **BC-14 removals.** `/home` dropped `verification`, `demandAlert`, `topMatches`, `savedSearches` and added
   `watching`, `recentSearches`; `canceledTrip` stays (one UNION branch). `/driver/home` dropped `laterThisWeek` and
   `stats.avgDetourMinutes` and added `badges` and the D-01 fields.
2. **Caches** are 60 s with model-event invalidation (`CommuteSnapshot`, `TripPageSnapshot`, `PersonSnapshot`,
   `DriverChecklist::cachedSummary`). The supply version lives in the cache store per geohash5; search counts are
   cached per user and criteria.
3. **Walk origin:** saved Home on a going ride, Work on a way back, else the request origin.
4. **Search:** `dateFrom`/`dateTo` replaced by `dates[]`. `DEMAND_EXISTS` is no longer sent: a duplicate answers 200
   with the existing watch; a PATCH that makes a duplicate merges by ending the edited one.
5. **Notifications:** a group switch governs the push only; the inbox row is always written.
   `NOTIFICATION_CATEGORY_LOCKED` is renamed `NOTIFICATION_GROUP_LOCKED`.
6. **Photos:** there is no face-check provider, so every photo goes to the staff queue; a driver's photo is checked
   against the selfie there.
7. **Gender and date of birth** are locked after sign-up (`FIELD_LOCKED`); a legacy `prefer_not_to_say` can still be
   answered. The app-side gender-change pause is gone; a staff correction still pauses.
8. **Q-9:** organization email proof no longer stores the address.
9. **Seat plan:** `membershipId` is the seat request id. Declining a move when the new car has no room makes the old
   car keep that weekday. Activating a smaller car no longer refuses when no booked rider loses a seat: the trip's
   seats are capped (a paused trip still refuses too few seats, `COMMUTE_SEATS_EXCEED_APPROVED`, because its paused
   riders come back).
10. **Demand clusters:** key = hash(origin geohash6, destination place or geohash6, 30-min arrival bucket, union days
    mask of the overlapping-day component). Labels only from Areas and Places, never rider text.
11. **Pickup points (D-04):** a demand counts only when its start is within `geo.near_label_metres` of a public place;
    the point is the place, never the rider. The table is rebuilt whole by a unique job (60 s) on any demand change
    and by `demand:build-trips`. `tooFar` uses the minutes cap and minutes × 500 m against the metres cap.
12. **D-07:** the four items are a view (`groups[]`) over the existing five checks; `items[]` stays. Car photos are
    four `vehicle_documents` types. The requirement lives only in `DriverApplicationChecklist` (owner, 2026-11-29: no
    table rule, so it can be lifted without a schema change). `completed`/`of` count the four items. A driver approved
    before this reads `car_photos: missing` and stays verified. A replacement car doesn't need the photos (the rule is
    on submitting the application). `editableUntil` is `null` (editable until he submits).
13. **D-08 names:** the `declared*` fields are now plain: `expiresAt` (the name the vehicle upload already had, so one
    field carries the end date on both uploads), `make`, `model`, `colour`, `seats`, `plate`. The column is `details`
    (encrypted, destroyed with the file). `2026_12_03_100200` renames it and drops `ocr_payload` and `read_at` from
    both document tables, including the unused `ocr_payload` that predates D-08.
14. **D-09:** staff pick the reason code (default `other`) and the side on the dashboard; `talkToUs` is
    `name_mismatch`.
15. **Support chat:** read with `ticket.view`, reply with `ticket.resolve`; every reply and image opening is audited. One *open* conversation per member: when staff close it, her next message starts a new one and the old one stays as history. A conversation is created by her first message, not by opening the screen.
16. **Last payment method:** the method of her latest payment with a method comes first; then the staff order.
17. **D-08 optional fields:** the server doesn't require any typed field, so a photo is never refused for a missing
    one and the reviewer can fill it in. The app should ask for all of them. Car fields are ignored on other types.
18. **D-08 corrections:** each of these screens now links to the licence photos beside what he typed. On the application, replacement-car and renewal screens the reviewer can correct the plate,
    make, model, colour and seats on the licence; the end date too (on a renewal it is the required new date). A blank
    box keeps what he typed. The approved plate (correction, else his) replaces the car's; make, model and colour
    change only when the reviewer corrects them. A plate another car has refuses the approval
    (`DRIVER_DUPLICATE_DETECTED`). A refused renewal forgets what he typed on it.
    No renewal is approved without a person; `verification.auto_approve_confidence_percent` is removed.
19. **D-08 end dates and seats:** an approved level ends on the reviewer's date, else (driving licence) the date from
    the licence details, else the earliest future date typed on its photos. So an approved national ID now ends on its
    typed date (only the ID and driving licence take one, and approving a re-sent paper drops a lapsed date). Correcting a driving licence's date also updates `licence_expiry`, which gates driving. "Raise it to 4
    once approved" is the existing seats change, capped by the reviewer's `approvedSeats`; the licence seats don't cap
    the reviewer.
20. **D-06:** every new draft from `POST /commutes` starts from Home → Work (Work → Home for a way back), which covers
    Start over without the server having to remember that one happened. Home and Work within 200 m fill nothing.
21. **Search budget:** measured as the other aggregates are, with the 60 s offer snapshots warm: 11 queries for a first
    search, 10 repeated, for 1 and for 10 results; 23 with every cache empty, also the same for both. `CommuteSnapshot`
    now carries the linked return. `match_scores` is unique per search and day and written in one statement. Search
    ends without a label are named from the cached public places (the nearest within 500 m).

### Deviations

- The last two groups of work were committed as two larger commits rather than one per item, because the guide,
  routes and OpenAPI list were shared by every item.
- Two older tests were rewritten to the D-36 rule (a smaller car caps the trip's seats when nobody loses one):
  `VehicleChangeTest` › "refuses the whole swap…" and `PatrolServerFixesNovember20Test` › "still refuses the switch
  when one day offers the default seats". `POST /bookings/{id}/seat-move/decline` joined the idempotent routes.
- `POST /driver/vehicles/{id}/documents` with a past `expiresAt` now answers `DOCUMENT_EXPIRED` instead of
  `VALIDATION_FAILED`.

### Left for later

- D-07: the driver app must upload all four car photos before this reaches staging or production; without them no new
  application can be submitted.
- D-04: drag-the-line via points and "Change" on Home or Work redrawing are the existing `PUT /commutes/{id}/route`;
  no new call.

## Merge of main (support chat, campaigns)

`main` (2026-11-28) brought its own support chat and the dashboard campaigns.

- **Kept:** `main`'s support chat (`app/Domains/SupportChat`, `2026_11_28_120000_create_support_chat_tables.php`, its
  three `/support/chat` endpoints, dashboard page, saved replies, support hours and out-of-hours reply) and campaigns.
- **Deleted:** the step 5 support chat: `app/Domains/Support`, `2026_12_02_101000_create_support_conversations.php`,
  `SupportConversationController`, `SendSupportMessageRequest`, the three `/support/conversation` routes, the
  `SupportChats` page, its view, route, menu entry and texts, and `tests/Feature/Support/SupportChatTest.php`.
  No server outside a developer machine had run that migration (`main` and `staging` don't have it).
- **Added to `main`'s support chat for A-10** (`2026_12_03_110000_add_context_and_image_to_support_messages.php`):
  `context` and one `image` on a message (`body` is optional with an image), `hasImage` and `context` on every
  message, `expectedReplyMinutes` from `support.expected_reply_minutes`, the context and photo on the dashboard,
  audit of every reply and photo opening, and the `support_reply` outbox `dedupeKey`.
- **`support_reply`** is in the `messages` group (A-08), so she can turn its push off. `main` had it always on.
- **Campaigns:** `campaign_service` is in a new group, `reminders`, on by default and not locked (owner,
  2026-11-29: service reminders alert people). `campaign_marketing` is in `news`, off by default, and as on `main`
  it is not written to the inbox either while `news` is off. Sends go through the outbox with
  `dedupeKey = campaign:{deliveryId}`; the delivery names its inbox row in advance so read counts still work.
- **Left as it was:** the campaign sending hours (09:00–21:00) and batch size are constants, not dashboard settings.
  Campaign sends share the outbox's high-priority queue with ride-day pushes, as announcements do; a large
  campaign could delay them, so a separate queue is worth adding before the member base grows.

## Fixes found by the mobile M0 work

Branch `feat/new-design`, 2026-11-30.

- **`{}` placeholders.** `nextJourney` and Driver Home's request rows are built with `resolve()`. Recent searches
  drop their unused filters after `toArray()`, because `resolve()` there loses the typed OpenAPI schema. Tests:
  `HomeScreenTest`, `RecentSearchCountsTest`.
- **One booking card.** Home, the booking detail and Activity worked her card out separately and could disagree.
  `PassengerBookingCard` is now the only place: live phase, today, pausing, deleted or paused trip, open no-show
  dispute. Activity loads bookings with their trips and attendance (a fixed number of queries) and adds a few per
  ride under way. Test: `HomeJourneyStatesTest` › "gives one card for a ride…".
- **`GET /driver/onboarding-summary` (D-03).** `SummariseDriverOnboardingAction`,
  `DriverOnboardingSummaryTest`. Cleanest reading where the brief was unclear: signed in with an active account, no
  application needed; "typical seat" is today's price of the routed Home → Work road, as the price preview of the
  draft prefilled from it; the active car once its seats are approved, otherwise Standard over the minimum seat
  divisor; `data: null` without both places or with them within 200 m. No commission field and no ETag.
- **Guide.** The old "commission on top" rule is gone from 4.7, 4.16 and the open questions.
- **Driver Home request card (D-01, D-13), owner chose to store the impact.** Rows are the requests-list rows,
  cached 60 s per driver state version. `impact` is saved on `seat_requests` (`2026_12_04_100000`, reversible) by
  `StoredRouteImpact` and the queued `RefreshRouteImpacts`: on a change to the request, the day's riders, times or
  status, or the commute's stops; `requests:refresh-route-impacts` (every minute) covers rows that are due: the day
  locked or passed, 24 h elapsed, or never measured (which backfills existing rows). A change marks the rows
  unmeasured at once. Owner (2026-11-30): no "calculating" state; Home measures an unmeasured row before answering,
  without saving it, and a routing failure hides the figures instead of failing Home. Five requests: 11 queries
  cached, 42 cold with saved figures (33 before), about 25 more for each unmeasured row, so the 12-query and 250 ms
  targets can be missed while the queue is behind. A `null` impact now gives `null` arrival figures in `fit`. The
  list and detail measure live. Settings changes (detour limit, lock hours) reach Home within 24 h. Tests:
  `StoredRouteImpactTest`, `HomeScreenTest`.
