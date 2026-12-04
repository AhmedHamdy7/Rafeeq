# RAFEEQ — Mobile API Guide

> **Who this is for:** the Flutter team building the 47 designed screens.
>
> **What it answers:** for every screen, which endpoints it runs on, what each field means, and
> what is not built yet — so you can start on the screens that are ready and know exactly which
> ones to leave until later.
>
> **Two documents, different jobs.** This is the *guide*: screen mapping, field meanings, rules
> you cannot see in a schema. The **OpenAPI document** is the *contract*: exact types, request
> shapes, every error code per endpoint. Generate it with `composer openapi`, or read it at
> `/docs/api` on any running instance. Where the two ever disagree, **the OpenAPI document is
> generated from the code and therefore right** — tell us and we will fix this file.
>
> **Base URL:** `{host}/api/v1` · **Auth:** bearer token · **Format:** JSON only.

**Last updated:** 2026-12-02 · **355 endpoints live** · Phases 0–7, 9 and 11 complete · 10, 12 and 13 all but a decision each

---

## Summary

### What is ready

**355 endpoints live** and tested, across the 47 designed screens:

| | Count | Covers |
|---|---|---|
| ✅ **Fully served** | ~32 screens | Sign-in and sign-up · verification · driver and vehicles · publishing a commute · search and matching · seat requests · the group · the live trip · **ratings and reviews** · **the Safety Centre** (SOS · trusted contacts · reports with evidence · blocking · live share) · notifications inbox · trip chat |
| ⚠️ **Served, missing a field or two** | ~8 screens | Each one says exactly what is absent, in the screen index. |
| ⛔ **Not served** | ~3 screens | Payments and the wallet (34) · a driver cancelling a single day (43, 45, 46). Both have a phase and a reason in section 7. |
| 🚫 **No API needed** | 4 screens | Device states, or static copy. |

### Where to start

The suggested order is in **Build order** below. In short: sign-in (5→6→7→8) → verification (15, 30)
→ home (9) → search (10, 11, 12) → seat request (13, 14) → trips and the group (19, 20) → then the
driver side (23, 24, 25, 31, 28, 29) → and the live trip last (17, 36, 40, 41).

If you would rather see the lifecycle before building any of it, **2.1** walks the whole cycle as an
ordered sequence of calls, against accounts that are already seeded on staging.

**How this file is laid out.** Sections 1 to 3 are global: the conventions every response obeys, the
suggested build order, and the index of all 47 screens. Then **4.1 to 4.16 are one chapter per
feature** — auth, account, verification, driver, commutes, search, bookings, pickup points, the live
trip, groups, home, safety, ratings, notifications, chat, money. Open the chapter for the feature you
are building: its endpoints, the shapes they return, and a card naming its screens are all in that
one place. 4.0 is a flat index of every endpoint if you only need to find where something is
described.

### Seven things to know before you start

1. **Every response has the same shape** (`success` · `data` · `meta`?). Errors do too, carrying
   `error.code` — **switch on the `code`, never on the message text.** The text is translated and
   will change; the code will not.
2. **All money is in piastres** (`*Piastres`) — whole numbers, never decimals. 8000 = EGP 80. Never
   divide by 100 and store the result.
3. **Times are UTC in ISO 8601**, with a local wall clock alongside where it matters for display.
   Anything named `*Local` is for showing only — **never compute with it.**
4. **Days are a bitmask**: Sat 1 · Sun 2 · Mon 4 · Tue 8 · Wed 16 · Thu 32 · Fri 64. "Sunday to
   Thursday" is 62.
5. **Privacy is built into the API, not into the screen.** A phone number, a full name and a gender
   are **never** returned about another person, and a meeting point comes back **fuzzed** until the
   booking is confirmed. You do not need to hide anything in the UI — we do not send it.
6. **Every list that grows with use is paginated.** Use `meta.hasMore`, not the row count.
7. **`null` means "not known", not zero.** A `null` rating means nobody has rated that person yet —
   **do not draw it as nought stars.**

### This file is kept current

Updated with **every new endpoint and every phase completed**, and
`tests/Feature/MobileApiGuideTest.php` fails the build if it drifts: every endpoint named here must
exist, every live endpoint must be named here, and the `nextStep` values must match the enum. So
this file **cannot go stale** without the build going red. The last-updated date is above; the change
log is at the end.

---

## 1. Conventions

Everything in this section applies to every endpoint. Read it once.

### 1.1 The response envelope

Every response, success or failure, has the same outer shape.

**Success:**

```json
{
  "success": true,
  "data": { },
  "meta": { "page": 1, "perPage": 20, "total": 84, "lastPage": 5, "hasMore": true }
}
```

| Field | Meaning |
|---|---|
| `success` | Always `true` on 2xx. Do not use it as your only check — use the HTTP status. |
| `data` | The payload. An object, an array, or occasionally a single flag like `{"revoked": true}`. |
| `meta` | **Present only on paginated endpoints.** Absent — not `null` — everywhere else. A client model that requires it will fail to parse most responses. |

**Failure:**

```json
{
  "success": false,
  "error": {
    "code": "BOOKING_DEADLINE_PASSED",
    "message": "This commute stopped taking bookings for that day.",
    "fields": { "tripDate": ["2026-09-27"] }
  }
}
```

| Field | Meaning |
|---|---|
| `error.code` | A stable machine code. **Switch on this.** It never changes for a given condition; the message might. |
| `error.message` | Ready to show a person, already in their language (see 1.4). Do not build your own copy from the code. |
| `error.fields` | Extra context, always a map of `string` → `array of string`. For validation it is field name → messages. For a domain refusal it is whatever helps you explain: `allowed`, `currentStatus`, `closedAt`, `windowMinutes`. Sometimes `{}`. |

### 1.2 Authentication

```
Authorization: Bearer {accessToken}
```

Three endpoints need no token: `POST /auth/otp/request`, `POST /auth/otp/verify`,
`POST /auth/session/refresh`. Everything else does.

| Token | Lifetime | Notes |
|---|---|---|
| `accessToken` | **15 minutes** | Short on purpose. Expect 401s in normal use and refresh. |
| `refreshToken` | **60 days** | **Single use.** Every refresh returns a NEW refresh token; the old one is dead. Store the new one before you use it. |

**Reusing a refresh token is treated as theft**, not as a mistake: the whole session family is
revoked and you get `AUTH_SESSION_REUSE_DETECTED`. If two of your threads refresh at once, one
of them will kill the session. Serialise refreshes behind a single lock.

On `401` with `AUTH_DEVICE_REVOKED` the device was signed out remotely — clear local state and
go to the phone screen. On plain `UNAUTHENTICATED`, refresh once and retry.

**Four access tiers.** A 403 is not always a bug:

| Tier | Means | Reachable with |
|---|---|---|
| public | no credential | OTP + refresh only |
| signed-in | valid token, account may be suspended or profile half-finished | `auth/me`, logout, devices, consents, preferences, onboarding state, verification centre |
| active, profile complete | not suspended, profile complete | **everything a passenger does** — search, seat requests, bookings, groups, the live trip, ratings, safety |
| verified | the above **plus** an approved `government_id` | **publishing and running a commute only** — the application, vehicles, and the Create Commute form and its drafts need none of it |

🔴 **A passenger needs no identity verification.** She books with a verified phone number and
nothing more. The driver approves each seat request by hand and sees the passenger's trust level
before she does, and a driver who wants a higher bar sets her own `minRating` and trust filters —
her choice rather than a blanket platform rule.

The asymmetry is deliberate: the person **carrying** strangers is checked, the person riding is
vouched for by the driver who agreed to carry her. So `VERIFICATION_REQUIRED` now only ever comes
back from the driver surface.

`ACCOUNT_SUSPENDED` and `ACCOUNT_PROFILE_INCOMPLETE` are **403, deliberately not 401** — the
session is fine, so do not throw it away and restart at the phone screen.

`ACCOUNT_SUSPENDED` carries screen 35's data in `error.fields`, each as a one-item list like
every other field: `caseNumber`, `reasonCode`, `suspendedAt`, `reviewDueAt`, and **`permanent`**
(`"true"` for a ban, `"false"` for a suspension) — so a client that meets it in the middle of a flow
can show the screen without another call. 🔴 `permanent: ["true"]` on **any** call, `GET /home`
included, means open the Account restricted screen now; do not wait for the next sign-in.

### 1.3 Pagination

Paginated endpoints take `?page=` and `?perPage=` (default 20, max 100) and return `meta`.

**Use `meta.hasMore`**, not "did I get fewer rows than I asked for". The two disagree when a row
is filtered after the query.

Paginated today: `GET /matches` · `GET /my-bookings` · `GET /driver/bookings` ·
`GET /seat-requests` · `GET /driver/seat-requests` · `GET /pickup-requests` ·
`GET /driver/pickup-requests` · `GET /groups` · `GET /groups/{group}/members` ·
`GET /groups/{group}/absences` · `GET /account/devices`.

**Not paginated, by design:** `GET /home` and `GET /driver/home`. Each part is capped at what
the screen shows, so the response cannot grow with use — a passenger with 400 bookings gets the
same size payload as one with three. "See all" goes to the paginated list.

### 1.4 Language

```
Accept-Language: ar    (or en)
```

Arabic is the default. This changes `error.message` and any human-facing string we generate. It
does **not** translate user content — a driver's note comes back as they typed it.

### 1.4.1 App version (send it on every request)

```
X-App-Platform: ios      (or android)
X-App-Version: 1.3.0
```

Optional, and strongly recommended. When both are present and staff have marked that version as
one that must update (below the minimum, or below the latest with force update on), **every** call
except `GET /app/version` answers **`426 APP_UPDATE_REQUIRED`**. Show the update screen and send her
to the store link from `GET /app/version` (4.19). Without the headers nothing is ever refused for
being out of date, so an install that does not send them relies on its own launch check alone.

### 1.5 Time

- Every instant is **UTC, ISO 8601**: `2026-09-27T05:05:00+00:00`.
- Fields ending `Local` are a **local wall clock for display** (`2026-09-27 07:05:00`) with no
  offset. Never compute with them.
- `timezone` accompanies recurring schedules (`Africa/Cairo`). A schedule is stored as a local
  time plus a zone, and each day's UTC instant is computed per day — **so the offset between
  `departureTime` and `departureAt` is not constant across a DST change.** Always use the
  instant on the specific trip.
- `*InMinutes` / `*InSeconds` countdowns are **the server's answer at the moment of the
  response**. They go stale immediately. Use them to correct the device clock, then count down
  from the matching instant. They are intentionally **negative** when the moment has passed.

### 1.6 Money

All amounts are **integer piastres** in a field ending `Piastres`. 1 EGP = 100 piastres.

Never hold money in a float. `88.20 * 3` is `264.59999999999997` in every language you will use.
Divide by 100 only at the moment you render.

A booking's money is **frozen at approval** and never recomputed. If the driver raises the price
tomorrow, your stored booking is still right.

### 1.7 IDs

Every id is a **26-character ULID** string: `01m3fa8h2bs9tqpfq86bnymd3c`. Treat them as opaque.
They sort chronologically, which is useful, but do not parse them.

### 1.8 Days bitmask

| Sat | Sun | Mon | Tue | Wed | Thu | Fri |
|---|---|---|---|---|---|---|
| 1 | 2 | 4 | 8 | 16 | 32 | 64 |

Sunday–Thursday (the Egyptian working week) = `62`. Any field named `*Mask` uses this.

### 1.9 Enums come back UPPER_CASE

Status-like values are returned upper case (`CONFIRMED`, `PASSENGER_NO_SHOW`, `IN_PROGRESS`) and
accepted either way on input. Type-like values stay lower case (`cash`, `one_ride`, `women_only`).
The OpenAPI document enumerates the exact set per field — do not infer it from an example.

### 1.10 Rate limits

A `429` always carries `Retry-After` (seconds). Honour it; do not retry on a fixed backoff.
OTP request and verify, and search, are the limited ones.

### 1.11 Privacy rules that affect what you receive

These are enforced on the server. You do not need to hide anything — we do not send it.

| Rule | What it means for you |
|---|---|
| **No phone, full name, email or gender of another member, ever** | Another person is always a `person` object (see 5.1): public first name, trust level, badges, numbers. There is no endpoint that returns more. |
| **Meeting point is fuzzed until the booking is confirmed** | `meetingPoint.isExact: false` means the coordinates are rounded to ~110m. Show the area, not a pin on a door. |
| **Plate number only on a confirmed booking** | `vehicle.plateNumber` is `null` otherwise. Colour and model are always there — that is what identifies the car at a gate. |
| **No GPS trail endpoint exists** | You can read the car's *current* position during a run. The history is kept for disputes, read by support, and deleted after 90 days. |

### 1.12 Idempotency-Key on push actions

Every POST a push button can call takes an optional **`Idempotency-Key`** header (≤ 100 characters,
a UUID per tap): `POST /seat-offers/{offer}/accept` and `/decline`, `POST /seat-offers/groups/{group}/accept`
and `/decline`, `POST /seat-requests/{seatRequest}/counteroffer/accept`, `POST /change-proposals/{proposal}/respond`,
`POST /driver/seat-requests/{seatRequest}/approve` and `POST /trips/{trip}/start`.

- The same key with the same body returns **the first answer again, byte for byte** (also a refusal), with
  the header `Idempotent-Replayed: true`. A retry or a double tap never makes a second booking.
- The same key with a **different body** answers `422 IDEMPOTENCY_KEY_REUSED`.
- Keys are per signed-in member and kept 24 hours. Without the header nothing changes.
- A tap after the state moved answers the normal refusal (`SEAT_OFFER_CLOSED`, …); show it as a local
  notification ("Someone was quicker").

### 1.13 Undo

An action that can be undone answers **`meta.undo: { token, until }`**. Today: the driver declining a
request (`POST /driver/seat-requests/{seatRequest}/reject`). Later steps add accept, suggest, swap and
cancel a day.

- The change is saved at once. Everything the other person would be told or charged (push, inbox row,
  `card.updated`, seat offers, fees) waits until `until` (now + the `ui.undo_seconds` setting, 10 s).
- `POST /undo/{token}` inside the window reverts it and **nothing is ever sent**. After `until`, or once
  something depends on it (she withdrew, …), it answers **`410 UNDO_EXPIRED`**. `404` for somebody
  else's token. Answers `{ action, undoneAt }`.
- Show the snackbar until `until`; never hold the request back on the phone, the result must survive the
  app being closed.

### 1.14 Cheap revalidation (ETag) on Home

`GET /home`, `GET /driver/home` and `GET /driver/drives` answer an **`ETag`** header (`Cache-Control: private, no-cache`). Send it
back as **`If-None-Match`** when the tab is shown again: an unchanged Home answers **`304`** with no body,
and the server runs none of the Home queries. The tag changes on any change to your cards, any new inbox
row, at midnight Cairo, and at the next time-driven change (a departure, a deadline, at most every
5 minutes for the parts that depend on other people's trips).

### 1.15 The card: five tags and the step line

Every card the app draws (Home's `upNext.homeCard` today; requests, bookings, offers and Activity rows in
later steps) carries the same **`card`** object, decided by the server:

```json
"card": { "tag": "NEEDS_YOU", "reason": "pickup_suggested", "steps": ["requested", "booked", "ride_day", "done"],
          "stepIndex": 0, "stepLabel": "your_answer", "priority": 20, "updatedAt": "2026-10-17T15:40:00+00:00" }
```

| Field | Meaning |
|---|---|
| `tag` | Only five: `WAITING` · `NEEDS_YOU` · `BOOKED` · `LIVE` · `DONE`. The reason never becomes a tag. |
| `reason` | A closed list that picks the title. Passenger: `waiting_for_driver` · `accepted` · `declined` · `no_answer` · `closed_by_you` · `pickup_suggested` · `seat_offered` · `on_waiting_list` · `booked` · `today` · `driver_on_the_way` · `driver_waiting` · `on_board` · `arrived` · `driver_running_late` · `driver_cancelled` · `cancelled_by_you` · `missed` · `checking_dispute` · `time_change` · `seat_swapped_out` · `trip_pausing` · `seat_back_offered` · `trip_deleted` · `new_car` · `unpaid_reported`. Driver: `request_new` · `request_waiting_rider` · `request_auto_booked` · `request_expired` · `waitlist_waiting` · `waitlist_offered` · `rider_booked` · `rider_cant_come` · `drive_next` · `drive_today` · `drive_live` · `drive_done` · `fee_due` · `fee_overdue` · `fee_paid` · `paper_ending` · `paper_expired` · `photo_retake` · `verification_unfinished` · `verification_checking` · `setup_unfinished` · `open_no_request` · `trip_pausing` · `trip_paused` · `rating_received` · `riders_need_trip`. |
| `steps` | Always `requested · booked · ride_day · done`, except the driver's waiting-for-the-rider card: `asked · suggested · her_answer · booked`. |
| `stepIndex` · `stepLabel` | The current step (0–3) and, when the moment differs, the label that replaces its name: `requested` · `your_answer` · `waiting_list` · `seat_opened` · `booked` · `ride_day` · `running_late` · `missed` · `checking` · `cancelled` · `declined` · `closed` · `no_answer` · `ends` · `last_ride` · `your_seat` · `done` (and `asked` · `suggested` · `her_answer`). `null` means the step's own name. |
| `priority` | Home's order; lower comes first. |

Realtime: when a card changes you get **`card.updated { kind, id }`** on `private-user.{userId}` (6.2);
refetch only that section (or Home, with its ETag).

---

## 2. Build order

The order that keeps you unblocked. Each step only needs the ones above it.

| # | Screens | Why here |
|---|---|---|
| 1 | 5, 6 — phone, OTP | Nothing works without a token. |
| 2 | 7, 8 — basic profile, role | `profileStatus` gates the `active` tier. Until it is `BASIC_COMPLETE` most endpoints 403. |
| 3 | ~~2, 3, 4~~ | 🔴 **Gone.** The local PIN, biometric login and account switching left the MVP — no PIN setup, no PIN entry, no "forgot PIN", no account picker. Session restore is silent. Skip straight to step 4. |
| 4 | 15, 30 — verification centre, identity capture | 🔴 **No longer blocks booking.** `verified:government_id` now gates **only publishing a commute** — since F2-1 even the driver application and vehicles take the ID in any order. A passenger books with a verified phone number and nothing else, so you can build steps 5–8 before this one. Still build it: it drives the home banner, the trust level a driver sees when deciding on your request, and her optional `minRating`/trust filters. |
| 5 | 9 — home | One call. Gives you a real screen early and exercises the envelope, the person shape and the verification banner. |
| 6 | 10, 11, 12 — discover, filters, match details | The search engine. Read 4.6 first; the score breakdown is designed to be shown. |
| 7 | 13, 14 — seat request, done | First write path with a domain refusal you must render properly. |
| 8 | 19, 20 — trips, group | The lists. Pagination matters here. |
| 9 | 23, 24, 25, 31 — driver home, publish, review, vehicle | The driver side. 31 needs the document upload flow from step 4. |
| 10 | 28, 29 — request review, pickup approval | Driver decisions. |
| 11 | 17, 36, 40, 41 — active trip, check-in, no-show, wait timer | The live run. Needs a WebSocket (section 6) and is the most stateful part. |
| 12 | 21, 22, 26, 27, 35 | Account screens. 22 and 26 have no API yet (section 7). |

---

### 2.1 The whole cycle, request by request

The section above says which screens to build first. This one says what the calls actually look like
**in order**, so the lifecycle is visible before you build any of it — and every request below works
today, against the seeded demo data.

Two accounts travel through it. Where the two columns sit side by side, the passenger's call and the
driver's call are both needed for the step to complete.

> **Follow along:** the staging database is seeded with the accounts in the table at the end of this
> section, and `RAFEEQ_DEV_OTP_CODE` is set, so every OTP is the same six digits. You can run the
> whole sequence with `curl` before writing a line of Dart.

#### A. Getting a token (both roles)

```
1  POST /auth/otp/request          { phone, purpose: "authentication", device: {...} }
   → 202  { challengeId, expiresInSeconds, resendAfterSeconds }

2  POST /auth/otp/verify           { challengeId, code, device: {...} }
   → 200  { user: {...}, session: { accessToken, refreshToken, ... }, nextStep }
```

🔴 **`nextStep` is the router for the whole app, and reading it is the difference between a client
that works and one that guesses.** There are exactly five values, and the server picks one in this
order of precedence:

| `nextStep` | Show | Why it outranks what follows |
|---|---|---|
| `PHONE_OTP` | Screen 5 | No usable session. Returned by refresh when the token is dead, so you have one vocabulary for "go back to the phone screen" rather than inferring it from a 401. |
| `RESTRICTED_ACCOUNT` | Screen 35 | A **permanently banned** account must never be routed home, whatever else is true. 🔴 **Only a ban** (AUTH-19, F1-3): a **suspension** routes like any other account — normally `HOME` — and you show the suspension banner from `user.suspension` (`permanent: false`) with **Appeal**; her trips are readable and every write answers `403 ACCOUNT_SUSPENDED`. A **driver-only** restriction does NOT return this — that person goes `HOME` with full passenger access, and you detect it from `GET /driver/eligibility`, which returns the `driver_suspended` blocker with a message and `nextStep: CONTACT_SUPPORT`. Her commutes also stop appearing in search, and publishing answers `403`. |
| `BASIC_PROFILE` | Screen 7, then 8 | The profile is unfinished, so it is resumed — never skipped. |
| `ROLE_SELECTION` | Screen 8 | Passenger / Driver / Both. The profile is saved and no role is chosen yet (AUTH-02). |
| `HOME` | Screen 9 | Nothing is outstanding. Read `user.capabilities` and `activeMode` to pick which home. |

Do not infer the destination from which fields happen to be null, and do not add a sixth case of
your own: `GET /auth/me` returns the same field and is reachable **while suspended**, which is how
the app recovers if it ever loses its place.

> 🔴 **Since 2026-11-10 (AUTH-02):** a cold start with the profile saved but no role chosen answers
> **`ROLE_SELECTION`**, on sign-in, refresh, `GET /auth/me` and `GET /account/onboarding-state` alike.
> The sequence is: `PUT /account/profile/basic` → `ROLE_SELECTION` → `POST /account/initial-role`
> → `HOME`, and reopening the app in the middle of it lands on Role.
>
> **If you still send `registeredRole` with the profile, nothing changes for you.** The role is
> recorded in the same request and you go straight to `HOME`, exactly as before. The new screen is
> opt-in, so you can adopt it whenever suits you.

> ⚠️ **Identity verification is not in this list, on purpose.** It is not a step in sign-up — it is a
> gate on specific endpoints, which answer `403 VERIFICATION_REQUIRED` naming the levels they want.
> So a person reaches home and browses first, and only meets verification when they try to ask for a
> seat. Drive that screen from `GET /account/verifications` and from the home banner, never from
> `nextStep`.

```
3  PUT /account/profile/basic      { fullName, gender, dateOfBirth }
   → 200   profileStatus becomes BASIC_COMPLETE, nextStep: ROLE_SELECTION

3b POST /account/initial-role      { role: "passenger" | "driver" | "both" }
   → 200   capabilities filled in, nextStep: HOME
```

Until step 3 succeeds most endpoints answer `403 ACCOUNT_PROFILE_INCOMPLETE`. The seeded accounts
are already past both steps.

**Step 3b is new and step 3 did not change for you.** If you keep sending `registeredRole` in step
3 — as every build does today — the role is recorded there, `nextStep` is `HOME`, and you can skip
3b entirely. Omit it and you get the role screen instead. Both are supported; pick whichever suits
your release.

Two things about 3b worth knowing before you wire it:

- **It is safe to retry.** Enrolling twice is the same as enrolling once, so a timeout you are not
  sure committed can simply be sent again.
- **`both` starts on the Passenger home**, and the driver walkthrough runs the first time the driver
  side is opened — not at the end of sign-up. Record that it was shown with
  `PATCH /account/preferences { driverWalkthroughSeen: true }` so a second device does not replay it.

If the app is killed anywhere in this sequence, ask `GET /account/onboarding-state` at launch and
follow its `nextStep`. It is reachable before the profile exists and while suspended, which is
exactly when you need it.

```
4  POST /account/verifications/government_id/documents    multipart: kind, file
   POST /account/verifications/government_id/documents    (the second side)
   POST /account/verifications/government_id/submit
   → 200   status becomes PENDING, and a human decides
```

🔴 **Submitting is not being verified.** A reviewer approves it, so on a fresh account the next step
is a wait — which is why the seeded accounts come pre-approved. `GET /account/verifications` is what
screen 15 renders while waiting.

```
5  POST /auth/session/refresh      { refreshToken }
   → 200  a new pair
```

Access tokens last **15 minutes**. Refresh on a `401 AUTH_SESSION_EXPIRED` and retry the original
request once — this is the single most common reason a client "randomly stops working" after a
quarter of an hour.

#### B. Passenger: finding a seat and asking for it

```
6  GET /home
   → 200  greeting · verification banner · nextJourney · topMatches · savedSearches

7  GET /search/commutes?origin[lat]=..&origin[lng]=..&destination[lat]=..&
                        destination[lng]=..&daysMask=62&arriveBy=08:00&
                        maxWalkMinutes=15&maxDetourMinutes=15
   → 200  a ranked list; each row has commuteId, score + its breakdown, driver summary, vehicle

8  POST /commutes/{commute}/pickup-preview   { lat, lng }
   → 200  { addedMinutes, runTotalMinutes, maxDetourMinutes, pointMeters, tier, extraMinutes, withinLimit, polyline }
```

Step 8 creates nothing. It exists so the passenger can see the detour **before** committing to a
custom meeting point, and so your screen can grey out a point the driver would refuse.

```
9  GET /commutes/{commute}/reviews
   → 200  reviews with the reviewer's first name and a relative date, + meta.summary (4.13)

10 POST /commutes/{commute}/seat-requests
   { commitment: "one_ride"|"every_week", scheduledTripId?, requestedDaysMask?, seats,
     meetingPreference, introMessage, paymentType, agreedToRules: true }
   → 201  the request, status PENDING
```

🔴 **`agreedToRules` must be true and the refusals here are the ones to render properly**, not as a
generic error: `SEAT_UNAVAILABLE` (409 — taken while they were deciding), `BOOKING_DEADLINE_PASSED`
(422 — that day has already left; there is **no** earlier cut-off), `BOOKING_ALREADY_REQUESTED` (409),
`SEAT_REQUEST_WOMEN_ONLY` (403), `VERIFICATION_REQUIRED` (403 — send them to step 4 and bring them
back). A request on a **full** day is not refused: it comes back `201` with `kind: waitlist_application`
(4.7).

#### C. Driver: answering it

```
11 GET /driver/home
   → 200  nextRun · pendingRequests (count + first five) · stats

12 GET /driver/seat-requests
   → 200  each with the passenger's public summary and commitment

13 POST /driver/seat-requests/{request}/approve        → 201  { bookings: [...] }
   POST /driver/seat-requests/{request}/reject         { reason }
   POST /driver/seat-requests/{request}/waitlist
```

🔴 **Approval is the most dangerous operation in the platform** and the one place your UI must not
assume success: it runs under a row lock and can still lose to another approval on the last seat.
Handle `SEAT_UNAVAILABLE` on the driver's side too. A trial returns one booking; a recurring
membership returns one per committed day — one response shape for both.

```
14 GET /my-bookings            (passenger)      → 200  paginated
   GET /groups/{group}         (either)         → 200  overview · rules · members
```

Only now does the passenger get the **exact** meeting point and the vehicle's **plate**:
`BookingStatus::grantsExactDetails()` gates both until the booking is `CONFIRMED`. Before that the
point is deliberately fuzzed — see 1.9 and 4.1. Do not treat the coarse point as a bug.

#### D. The day of the trip

```
15 POST /bookings/{booking}/attendance  { answer: "coming" }   (passenger, evening check)
   POST /bookings/{booking}/skip                                 (passenger, "Skip tomorrow")
   → 200  the booking
```

🔴 **This is the DECLARED answer, not boarding.** It says "I intend to come". Who actually
travelled is step 19, and the driver records that. Skip cancels that day with the normal cancel rules.

```
16 POST /trips/{trip}/start                                  (driver)  → 201  the session
17 POST /trips/{trip}/status   { status: "EN_ROUTE" }         (driver)  → 200
   POST /trips/{trip}/location { points: [ {lat,lng,recordedAt,accuracyMeters,speedKmh,heading}, ... ] }
   → 200  { accepted, rejected, rejectedReason }
```

Positions are sent in **batches**, and `recordedAt` is the **device's** clock — a phone that loses
signal in a tunnel and sends six buffered points on the other side is describing six different
moments. The server bounds them; send what you recorded.

```
18 GET /trips/{trip}/location            (passenger on the run)
   → 200  { position, lastLocationAt }
   WebSocket: private-trip.{sessionId}   (section 6)
```

The socket is the fast path and this endpoint is the fallback. **Build the polling first** — a phone
on a bad connection at a bus stop is exactly what a live map is for and exactly where a socket fails
to open.

```
19 POST /trips/{trip}/check-in   { bookingId }      (driver)  → 200
   POST /trips/{trip}/no-show    { bookingId }      (driver)  → 200
   POST /trips/{trip}/wait-timers { bookingId, lat, lng }  (driver, within 150 m of her pickup)  → 201
   POST /bookings/{booking}/dispute { reason }      (passenger, 24 hours)  → 201 booking
```

🔴 The driver confirms attendance (decision D18) **and the passenger has 24 hours to contest it**.
Both halves are built; a client that ships the first without the second is shipping one party
deciding the other's bill with no recourse.

```
20 POST /trips/{trip}/status  { status: "IN_PROGRESS" }   (driver)  → 200
21 POST /trips/{trip}/complete                            (driver)  → 200
```

Completing from `EN_ROUTE` is refused — `IN_PROGRESS` first. `en_route` means she is still
collecting people, so finishing from it would record a journey nobody was on.

#### E. After the trip

```
22 GET /ratings/pending
   → 200  the journeys awaiting this person's rating, with rateableUntil. Includes ENDED_EARLY: at once for her, after the run for the driver

23 POST /bookings/{booking}/rating   { stars, comment?, tags? }
   → 201  your own rating; isVisible is false until the other side rates
```

🔴 **Both sides rate before either can read the other** (4.13). `isVisible: false` says nothing
about whether they have rated — do not word it as "waiting for them".

```
24 PATCH /ratings/{rating}      { stars?, comment?, tags? }
   → 200  — refused the moment it becomes visible, whatever editableUntil said
25 GET /ratings/about-me        → 200  what was said about you, with first names and meta.summary
26 POST /ratings/{rating}/report { reason }   → 201  flags for a human; removes nothing
```

#### F. Safety — available at every step above

```
POST /sos                              { isDiscreet?, lat?, lng?, tripSessionId? }  → 201
POST /sos/{sos}/cancel                                                              → 200
GET  /safety/emergency-contacts · POST · PATCH · DELETE
POST /trips/{trip}/live-share          { contactId? }   → 201  { url, token } ONCE
POST /incidents                        { category, description?, bookingId? }       → 201
POST /incidents/{incident}/evidence    multipart: kind, file                        → 201
POST /incidents/{incident}/appeal      { reason }                                   → 201
GET  /safety/blocked-users/preview?userId=                                          → 200  { bookingsToCancel, feePiastres, reason }
POST /safety/blocked-users             { userId, reason? }                          → 201
```

🔴 **Every one of these works from a half-finished sign-up.** No verification gate, no complete
profile, no active trip. That is deliberate — somebody in trouble at a roadside will not finish
uploading a national ID first — so **do not gate the safety button in your own navigation either.**

#### No PIN, no biometric login, no account switching

🔴 **Removed from the MVP** (Feature 01 v3 §10), and with them screens 2, 3 and 4. If you built
any of this, it can come out:

| Gone | What replaces it |
|---|---|
| PIN setup, PIN entry, forgot/reset PIN | Nothing. Session restore is silent — a valid refresh token gets you in. |
| `hasLocalPin` on the device payload and request | Nothing. The field is **ignored** rather than refused, so you can drop it from the app whenever suits you. |
| `pinLength` on auth responses | Nothing. |
| `purpose: "pin_reset"` on `/auth/otp/request` | Nothing — it is now a `422`. `authentication` is the only purpose. |
| ~~CREATE_PIN~~, ~~LOCAL_SECURITY_SETUP_OR_HOME~~ | See the `nextStep` table above. |
| Account switching | Nothing. One account per installation. |

**What to keep storing:** the refresh token, in `flutter_secure_storage`
(`AndroidOptions(encryptedSharedPreferences: true)`) — guarded by the device's own lock if you
like, but **not** by a PIN of ours. On a `401 AUTH_SESSION_EXPIRED`, refresh once and retry; on a
`401` from refresh itself the token is dead, so clear storage and return to the phone screen.

`biometricEnabled` still exists on `PATCH /account/devices/current/security`, but it is now a
**preference the devices screen displays** — it unlocks nothing and the server makes no decision
from it.

#### Accounts seeded on staging

| Phone | Who | What they already have |
|---|---|---|
| `01125847213` | Ahmed Ibrahim | **Both sides.** Driver: verified 5/5, a reviewed car, a weekday and a weekend commute, riders on the days ahead, requests in every state, past runs with ratings. Passenger: about 10 seats ahead, requests in every state, an open seat offer, every status in History, demands, recent searches, notifications |
| `01014531739` | Omar Aly | The same |
| `01033334444` | Mariam | Verified passenger · bookings · **a completed, rated trip** |
| `01011112222` | Nour | Approved **driver** · published commute · group · pending seat requests |

Ten published commutes, with days generated about a month ahead. Start at step 7 with Mariam or one of
the testers; start at step 11 with Nour or the testers. Every OTP is the fixed development code. As the
days pass, `php artisan demo:refresh` puts the testers' seats back onto the days ahead.

---

## 3. Screen index

Status: ✅ fully served · ⚠️ served, something named missing · ⛔ no API yet · 🚫 needs none.

### Sign-up and sign-in

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 1 | Splash / welcome | — | 🚫 Language toggle is local. |
| 2 | ~~Login (PIN)~~ | — | 🔴 **Removed from the MVP** (v3). Session restore is silent: a valid refresh token gets you in with no screen at all. |
| 3 | ~~Use another account~~ | — | 🔴 **Removed from the MVP** (v3). One account per installation. |
| 4 | ~~Forgot PIN~~ | — | 🔴 **Removed from the MVP** (v3). `purpose=pin_reset` is now a `422`. |
| 5 | Phone | `POST /auth/otp/request` | ✅ |
| 6 | OTP | `POST /auth/otp/verify` | ✅ Drive the countdown from `resendAvailableInSeconds`, and on 429 from `Retry-After`. |
| 7 | Basic profile | `PUT /account/profile/basic` | ✅ **Send `firstName` + `lastName`** (or `fullName` — both work). `lastName` optional. ⚠️ One thing still differs from your screen: it collects **workplace/university in this step** where we have a separate verification endpoint (section 8). Gender is **Woman/Man only** on both sides now (F1-2). |
| 8 | Role | `POST /account/initial-role` | ✅ **Now its own endpoint** (v3). Reached when `PUT /account/profile/basic` answers `nextStep: ROLE_SELECTION` — which happens when you omit `registeredRole`. Keep sending it in step 7 and this screen is skipped, exactly as today. |
| — | Onboarding recovery | `GET /account/onboarding-state` | ✅ Not a screen — call it at launch to find out which of 5–9 to open after an interrupted sign-up. |

### Search and matching

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 9 | **Home** | **`GET /home`** | ✅ One call: greeting, bell badge, verification banner, next **confirmed** journey with its `phase`, her check-in answer (every state F3P-01 → F3P-11: live progress, driver delayed, ended with alternatives, completed → rate), demand alert, top matches, saved corridors. **Leave Without Fee** → `POST /bookings/{booking}/exit-without-fee`; tapping a match → `POST /matches/{match}/opened`. "I'm coming" → `POST /bookings/{booking}/attendance`, "Skip tomorrow" → `POST /bookings/{booking}/skip` (`nextJourney.checkIn`). |
| 10 | Discover | `GET /search/commutes` | ⚠️ Vehicle, score and breakdown, walk and detour, commitment, seats, rules, rating and badges — all there. **Missing: `why[]`**, the match-reason chips. |
| 11 | Filters | local + `POST /saved-searches` | ⚠️ The **minimum-rating** filter has no data behind it until ratings exist (Phase 10). |
| 12 | **Match details** | `GET /search/commutes` | ⚠️ Rating and badges ✅. **Missing: the price breakdown** (route contribution ÷ passengers + platform fee) — blocked on an open money decision, section 8 — and **reviews** (Phase 10). |
| 18 | Create commute request | `POST /commute-demands` · `PATCH /commute-demands/{demand}` | ✅ `flexibilityMinutes` and `wantsReturnTrip` are stored and returned. **No budget any more** (S-2): remove the budget stepper. Edit and pause through `PATCH` (S-4). Return-leg *matching* itself is not built — the demand is recorded. |
| 42 | Matching spinner | — | 🚫 Loading state. |

### Verification

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 15 | **Verification centre** | `GET /account/verifications` | ✅ `level` / `of` / `percentage`, plus per level: state, `actionNeededReason` in the reviewer's own words, `expectedReviewMinutes`, `attemptsRemaining`. |
| 30 | Identity capture | `POST /account/verifications/{type}/documents` · `/submit` · `POST /account/consents` | ✅ `selfie` is an accepted type and kind: **one selfie image is the whole check, there is no liveness step** (PROF-14) — drop "blink" from the copy. Biometric consent: `POST /account/consents` with `type: "biometric"`. |

### Driver and publishing

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 23 | **Driver home** | **`GET /driver/home`** | ✅ One call: today's run, countdown, attendance counts, seats open, what to collect and what she keeps, approved passengers with their meeting points, a "Leave by" suggestion, the Later this week list, seat-opened and passenger-switched notices, pending requests with the full count, and her stats. A passenger who is not a driver gets an **empty** payload, not a 404 — the role switch lives on this screen. **"Can't drive a day"** → `POST /commutes/{commute}/days/{date}/cancel` (4.5). |
| 24 | Publish route | `POST /commutes` · `PUT /commutes/{commute}/route` · `PUT /commutes/{commute}/schedule` · `GET /commutes/{commute}/price` | ✅ The price is computed by RAFEEQ (read-only): show `seatPricePiastres` and `driverSharePiastres`. **Remove the price slider and tiers** (P-1). |
| 25 | Publish review | `GET /commutes/{commute}` · `POST /commutes/{commute}/publish` | ✅ |
| 31 | Vehicle capture | `POST /driver/vehicles` · `POST /driver/vehicles/{vehicle}/documents` | ⚠️ **Missing: a second vehicle photo** (one `photo_path` column), **`Seat belts (all seats)` is not modelled anywhere**, and **`Air conditioning` is modelled per COMMUTE** (`rules.ac`), not per vehicle as your screen has it. Section 8. |

### Bookings and groups

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 13 | **Seat request** | `POST /commutes/{commute}/seat-requests` · `POST /commutes/{commute}/pickup-preview` | ✅ The preview returns the detour for a point **without creating anything**, including the cumulative total for the whole run. |
| 14 | Request done | from the request's own response | ✅ |
| 19 | **Trips** | `GET /my-bookings` · `GET /driver/bookings` · `GET /seat-requests` · `GET /driver/seat-requests` · `GET /groups` | ⚠️ Five tabs × two roles, largely covered. **Missing: a per-trip earnings figure for the driver**, history with ratings (Phase 10), cancelled-with-refund state (Phase 8). |
| 20 | **Commute group** | `GET /groups/{group}` · `/members` · `/absences` · `POST /groups/{group}/leave` · `POST /groups/{group}/pickup-request` | ⚠️ Overview, rules and members ✅. **The `calendar` tab is designed but was never built in the prototype — needs a decision.** The `payments` tab is Phase 8. |
| 28 | **Driver request review** | `GET /driver/seat-requests` · `POST .../approve` · `.../reject` · `.../waitlist` | ⚠️ Rating, trips, commitment, badges ✅; the waitlist button ✅. **Missing: `Fit for your route 96%`** — a match score from the *driver's* side, which today is only computed for a passenger's search. |
| 29 | Custom pickup approval | `GET /driver/pickup-requests` · `POST .../approve` · `.../suggest-alternative` · `.../reject` | ✅ Three buttons exactly as designed, fuzzing until approval, and the detour checked against the **whole run** rather than the single request. |
| 46 | Cancel today (sheet) | — | ⛔ **No endpoint cancels one day.** Pause/archive stop the whole commute. Section 8. |
| 47 | Direction (sheet) | — | 🚫 Local. |

### Live trip

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 17 | **Active trip** | `GET /trips/{trip}` · `GET /trips/{trip}/location` · channel `private-trip.{sessionId}` | ✅ Status, timings, `isUnderway`, `lastLocationAt`, the live position, and **route deviation** (`deviationDetectedAt`). |
| 36 | **Pre-trip check-in** | `POST /bookings/{booking}/attendance` · `POST /bookings/{booking}/skip` | ✅ The evening check (P-22): push `evening_check` at 21:00 the evening before; **Yes** answers `coming`, **Skip tomorrow** cancels that day with the normal cancel rules (free more than 12 h ahead). |
| 40 | No-show | `POST /trips/{trip}/no-show` · `POST /bookings/{booking}/dispute` | ✅ The driver records it; the passenger has 24 hours to contest it. |
| 41 | **Driver wait timer** | `GET`/`POST /trips/{trip}/wait-timers` (the POST is "I've arrived", GPS-checked; **no "+2 min" any more**) | ⚠️ **There is deliberately no endpoint that stops a timer** — "She's here" is the check-in and "Mark no-show & depart" is the no-show, and both close it. **Missing: `Stop 2 of 3`** (needs an ordered pickup sequence) and `notified twice`, Call, Message (Phase 12). |
| 39 | **Route changed** | `GET /trips/{trip}` | ⚠️ The deviation is **detected and reported** on the trip session. **Missing: the push that tells you about it** (Phase 12) — today you learn of it by reading the trip. |
| 43 · 45 | Driver cancelled → backup · cancel confirmation | — | ⛔ Phase 9, blocked on section 8 #3. |

### Account

| # | Screen | Endpoints | Status |
|---|---|---|---|
| 21 | **Profile** | `GET /auth/me` · `GET /account/stats` | ✅ The three numbers come from `user_stats`. **Every rate is `null` until it has been computed — show a dash, not a zero.** Role switching needs a product decision. |
| 22 | Notifications | `GET /notifications` · `PATCH /notifications/read` · `GET`/`PATCH /notifications/preferences` | ✅ Inbox, unread badge and switches — section 4.14. Push needs a provider decision (FCM) before phones actually buzz; the inbox works without it. Trip chat is the next slice. |
| 26 | **Privacy & blocked** | `GET`/`POST /safety/blocked-users` · `GET .../preview` · `DELETE .../{user}` | ✅ Blocking works in **both directions** from the next search, and **cancels every upcoming booking the two share** — show the preview first. The id to block comes from `otherPartyUserId` on the booking once the trip has ended. 🔒 Nothing tells the blocked person, and the list is one-directional — who I blocked, never who blocked me. Privacy toggles themselves are yours/local. |
| 27 | Help & legal | `GET /account/consents` for versions | ⚠️ Static content is yours; the consent versions in force come from the API. |
| 35 | Account restricted | `GET /auth/me` → `user.suspension` · or the `ACCOUNT_SUSPENDED` (403) refusal's `error.fields` | ✅ Everything the screen shows now has a source: the reason as a sentence (`suspensionReason`, in the request's language), the **Reference** (`suspension.caseNumber`, e.g. `RF-482913`) and the **Expected update** (`suspension.reviewDueAt`). See the `user` object in 4.1. |

### Not built yet

| # | Screen | Phase |
|---|---|---|
| 37 | Rating | ✅ `GET /ratings/pending` · `POST /bookings/{booking}/rating` · `PATCH /ratings/{rating}` · `GET /ratings/mine`. 🔴 **Double-blind** — nothing tells you whether the other person has rated. Section 4.13. |
| 16 · 44 | **Safety centre · discreet alert** | ✅ `POST /sos` (with `isDiscreet`) · `POST /sos/{sos}/cancel` · `GET`/`POST /safety/emergency-contacts` · `PUT /safety/auto-share` · **Share Live Trip**: `POST /trips/{trip}/live-share` · `GET /safety/live-shares` · `DELETE /safety/live-shares/{share}`. Missing: Contact Support — section 7. |
| 32 | **Support / incident** | ✅ `POST /incidents` · `GET /incidents` · `GET /incidents/{incident}` (with `caseNumber`) · `POST /incidents/{incident}/evidence`. |
| 34 | Payment failed | ⛔ **8** — payments |
| 33 · 38 | Offline · location denied | 🚫 Device states |

---

## 4. Endpoint reference

Every field below is what you actually receive. Types are in the OpenAPI document; the column
here says what the value **means** and when it is `null`.

**One chapter per feature, and each one stands on its own.** 4.1 to 4.16 are the features; open the
one you are building and it has the endpoints, the shapes those endpoints return, and a card at the
top naming its screens and anything else it needs. The response shapes used to live together in
their own section at the end of the file, which meant reading two places a few hundred lines apart
to understand one call — so each shape now sits in the chapter that returns it. The only exception is
`person`, in **5**: it comes back from search, member lists, request reviews, attendance rows and
wait timers, so it belongs to no single feature.

Everything before this point is **global** — the envelope, auth, pagination, time, money and the
privacy rules in **1** apply to every chapter below, and are worth reading once before any of them.

### 4.0 Complete endpoint index

Every endpoint the API serves today, and where it is described below. `tests/Feature/MobileApiGuideTest.php`
fails if this list and the running routes ever disagree in either direction.

| Endpoint | Section |
|---|---|
| `POST /auth/logout` | 4.1 Auth and session |
| `GET /auth/me` | 4.1 Auth and session |
| `POST /auth/otp/request` | 4.1 Auth and session |
| `POST /auth/otp/verify` | 4.1 Auth and session |
| `POST /auth/session/refresh` | 4.1 Auth and session |
| `GET /account/consents` | 4.2 Account, devices, consents |
| `POST /account/consents` | 4.2 Account, devices, consents |
| `GET /account/devices` | 4.2 Account, devices, consents |
| `PATCH /account/devices/current/security` | 4.2 Account, devices, consents |
| `DELETE /account/devices/{device}/session` | 4.2 Account, devices, consents |
| `POST /account/initial-role` | 4.2 Account, devices, consents |
| `POST /account/capabilities/driver` | 4.2 Account, devices, consents |
| `GET /account/onboarding-state` | 4.2 Account, devices, consents |
| `PATCH /account/preferences` | 4.2 Account, devices, consents |
| `PUT /account/profile/basic` | 4.2 Account, devices, consents |
| `GET /account/stats` | 4.2 Account, devices, consents |
| `GET /account/record` | 4.2 Account, devices, consents |
| `GET /account/photo` | 4.2 Account, devices, consents |
| `POST /account/photo` | 4.2 Account, devices, consents |
| `DELETE /account/photo` | 4.2 Account, devices, consents |
| `POST /account/phone/change` | 4.2 Account, devices, consents |
| `POST /account/phone/verify` | 4.2 Account, devices, consents |
| `GET /account/reliability` | 4.2 Account, devices, consents |
| `POST /account/reliability/events/{event}/appeal` | 4.2 Account, devices, consents |
| `POST /account/reliability/groups/{groupId}/appeal` | 4.2 Account, devices, consents |
| `POST /account/reliability/groups/{groupId}/evidence` | 4.2 Account, devices, consents |
| `POST /account/suspension/appeal` | 4.2 Account, devices, consents |
| `GET /account/warnings` | 4.2 Account, devices, consents |
| `POST /account/warnings/{warning}/dispute` | 4.2 Account, devices, consents |
| `GET /users/{user}/public-profile` | 4.2 Account, devices, consents |
| `GET /users/{user}/avatar` | 4.2 Account, devices, consents |
| `GET /account/ride-rules` | 4.2 Account, devices, consents |
| `PUT /account/ride-rules` | 4.2 Account, devices, consents |
| `GET /account/comfort-preferences` | 4.2 Account, devices, consents |
| `PATCH /account/comfort-preferences` | 4.2 Account, devices, consents |
| `GET /account/verifications` | 4.3 Verification |
| `GET /account/verifications/documents/{document}` | 4.3 Verification |
| `POST /account/verifications/organization` | 4.3 Verification |
| `POST /account/verifications/{type}/documents` | 4.3 Verification |
| `POST /account/verifications/{type}/submit` | 4.3 Verification |
| `GET /driver/application` | 4.4 Driver application and vehicles |
| `POST /driver/application` | 4.4 Driver application and vehicles |
| `DELETE /driver/application` | 4.4 Driver application and vehicles |
| `PUT /driver/application/licence` | 4.4 Driver application and vehicles |
| `POST /driver/application/submit` | 4.4 Driver application and vehicles |
| `GET /driver/eligibility` | 4.4 Driver application and vehicles |
| `GET /driver/verification` | 4.4 Driver application and vehicles |
| `GET /driver/vehicles` | 4.4 Driver application and vehicles |
| `GET /driver/vehicles/{vehicle}` | 4.4 Driver application and vehicles |
| `GET /driver/vehicles/{vehicle}/seat-plan` | 4.4 Driver application and vehicles |
| `POST /bookings/{booking}/seat-move/decline` | 4.7 Seat requests and bookings |
| `GET /driver/profile` | 4.11 Home aggregates |
| `GET /driver/onboarding-summary` | 4.11 Home aggregates |
| `POST /driver/vehicles` | 4.4 Driver application and vehicles |
| `PATCH /driver/vehicles/{vehicle}` | 4.4 Driver application and vehicles |
| `POST /driver/vehicles/{vehicle}/activate` | 4.4 Driver application and vehicles |
| `POST /driver/vehicles/{vehicle}/documents` | 4.4 Driver application and vehicles |
| `GET /commutes` | 4.5 Commutes (driver) |
| `POST /commutes` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}` | 4.5 Commutes (driver) |
| `PATCH /commutes/{commute}` | 4.5 Commutes (driver) |
| `DELETE /commutes/{commute}` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/duplicate` | 4.5 Commutes (driver) |
| `PATCH /commutes/{commute}/auto-book` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/pause` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/pause-preview` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/delete-preview` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/upcoming-days` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/days/{date}/cancel-preview` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/days/{date}/cancel` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/pickup-preview` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/dropoff-preview` | 4.8 Pickup points |
| `GET /commutes/options` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/route-preview` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/price` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/road-demand` | 4.5 Commutes (driver) |
| `GET /commutes/{commute}/road-pickups` | 4.5 Commutes (driver) |
| `GET /driver/trips-riders-need` | 4.5 Commutes (driver) |
| `GET /driver/trips-riders-need/{clusterKey}` | 4.5 Commutes (driver) |
| `POST /driver/trips-riders-need/{clusterKey}/draft` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/publish` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/resume` | 4.5 Commutes (driver) |
| `PUT /commutes/{commute}/route` | 4.5 Commutes (driver) |
| `PUT /commutes/{commute}/schedule` | 4.5 Commutes (driver) |
| `POST /commutes/{commute}/seat-requests` | 4.5 Commutes (driver) |
| `GET /commute-demands` | 4.6 Search, demands, saved searches |
| `POST /commute-demands` | 4.6 Search, demands, saved searches |
| `PATCH /commute-demands/{demand}` | 4.6 Search, demands, saved searches |
| `GET /commute-demands/{demand}` | 4.6 Search, demands, saved searches |
| `DELETE /commute-demands/{demand}` | 4.6 Search, demands, saved searches |
| `GET /matches` | 4.6 Search, demands, saved searches |
| `POST /matches/{match}/opened` | 4.6 Search, demands, saved searches |
| `GET /places` | 4.6 Search, demands, saved searches |
| `GET /places/suggestions` | 4.6 Search, demands, saved searches |
| `GET /places/popular` | 4.6 Search, demands, saved searches |
| `GET /search/commutes/preview` | 4.6 Search, demands, saved searches |
| `GET /me/places` | 4.6 Search, demands, saved searches |
| `POST /me/places` | 4.6 Search, demands, saved searches |
| `PATCH /me/places/{place}` | 4.6 Search, demands, saved searches |
| `DELETE /me/places/{place}` | 4.6 Search, demands, saved searches |
| `GET /saved-searches` | 4.6 Search, demands, saved searches |
| `POST /saved-searches` | 4.6 Search, demands, saved searches |
| `DELETE /saved-searches/{search}` | 4.6 Search, demands, saved searches |
| `GET /me/recent-searches` | 4.6 Search, demands, saved searches |
| `DELETE /me/recent-searches` | 4.6 Search, demands, saved searches |
| `DELETE /me/recent-searches/{search}` | 4.6 Search, demands, saved searches |
| `GET /search/commutes` | 4.6 Search, demands, saved searches |
| `GET /search/commutes/browse` | 4.6 Search, demands, saved searches |
| `GET /commutes/{commute}/public` | 4.6 Search, demands, saved searches |
| `GET /bookings/{booking}` | 4.7 Seat requests and bookings |
| `PATCH /bookings/{booking}/cancel` | 4.7 Seat requests and bookings |
| `POST /bookings/{booking}/dispute` | 4.7 Seat requests and bookings |
| `GET /driver/bookings` | 4.7 Seat requests and bookings |
| `GET /driver/trips` | 4.7 Seat requests and bookings |
| `GET /driver/earnings` | 4.16 Money (screen 34, the group's `payments` tab, the Payments screen) |
| `PATCH /driver/commutes/{commute}/seats` | 4.5 Commutes |
| `GET /account/debt` | 4.16 Money |
| `GET /account/debt/statements` | 4.16 Money |
| `POST /account/debt/payments` | 4.16 Money |
| `POST /account/debt/entries/{entry}/appeal` | 4.16 Money |
| `POST /unpaid-rides/{unpaidRide}/paid` | 4.16 Money |
| `GET /groups/{group}/statement` | 4.16 Money |
| `GET /driver/seat-requests` | 4.7 Seat requests and bookings |
| `GET /driver/seat-requests/{seatRequest}` | 4.7 Seat requests and bookings |
| `POST /driver/seat-requests/{seatRequest}/approve` | 4.7 Seat requests and bookings |
| `POST /driver/seat-requests/{seatRequest}/reject` | 4.7 Seat requests and bookings |
| `POST /driver/seat-request-groups/{group}/approve` | 4.7 Seat requests and bookings |
| `POST /driver/seat-request-groups/{group}/reject` | 4.7 Seat requests and bookings |
| `POST /driver/seat-requests/{seatRequest}/waitlist` | 4.7 Seat requests and bookings |
| `POST /driver/seat-requests/{seatRequest}/counteroffer` | 4.7 Seat requests and bookings |
| `GET /driver/seat-requests/{seatRequest}/counteroffer-options` | 4.7 Seat requests and bookings |
| `POST /seat-requests/{seatRequest}/counteroffer/accept` | 4.7 Seat requests and bookings |
| `POST /seat-requests/{seatRequest}/counteroffer/keep` | 4.7 Seat requests and bookings |
| `POST /seat-requests/{seatRequest}/seen` | 4.7 Seat requests and bookings |
| `POST /seat-requests/{seatRequest}/counteroffer/decline` | 4.7 Seat requests and bookings |
| `GET /driver/commutes/{commute}/waitlist/by-day` | 4.7 Seat requests and bookings |
| `DELETE /driver/waitlist/{seatRequest}` | 4.7 Seat requests and bookings |
| `GET /driver/commutes/{commute}/swaps/preview` | 4.7 Seat requests and bookings |
| `POST /driver/commutes/{commute}/swaps` | 4.7 Seat requests and bookings |
| `GET /driver/seat-offers` | 4.7 Seat requests and bookings |
| `DELETE /driver/seat-offers/{offer}` | 4.7 Seat requests and bookings |
| `GET /driver/commute-occurrences/{trip}/navigation-route` | 4.7 Seat requests and bookings |
| `GET /driver/commutes/{commute}/change-proposals/preview` | 4.7 Seat requests and bookings |
| `POST /driver/commutes/{commute}/change-proposals` | 4.7 Seat requests and bookings |
| `GET /driver/change-proposals` | 4.7 Seat requests and bookings |
| `DELETE /driver/change-proposals/{proposal}` | 4.7 Seat requests and bookings |
| `GET /change-proposals` | 4.7 Seat requests and bookings |
| `GET /change-proposals/{proposal}` | 4.7 Seat requests and bookings |
| `POST /change-proposals/{proposal}/respond` | 4.7 Seat requests and bookings |
| `GET /driver/seat-requests/{seatRequest}/route-preview` | 4.7 Seat requests and bookings |
| `GET /my-bookings` | 4.7 Seat requests and bookings |
| `GET /seat-offers` | 4.7 Seat requests and bookings |
| `GET /seat-offers/{offer}` | 4.7 Seat requests and bookings |
| `POST /seat-offers/groups/{group}/accept` | 4.7 Seat requests and bookings |
| `POST /seat-offers/groups/{group}/decline` | 4.7 Seat requests and bookings |
| `POST /seat-offers/{offer}/accept` | 4.7 Seat requests and bookings |
| `POST /seat-offers/{offer}/decline` | 4.7 Seat requests and bookings |
| `GET /seat-requests` | 4.7 Seat requests and bookings |
| `POST /bookings/{booking}/attendance` | 4.7 Seat requests and bookings |
| `POST /bookings/{booking}/skip` | 4.7 Seat requests and bookings |
| `POST /bookings/{booking}/unpaid-report` | 4.7 Seat requests and bookings |
| `POST /bookings/{booking}/live-activity` | 4.7 Seat requests and bookings |
| `DELETE /bookings/{booking}/live-activity` | 4.7 Seat requests and bookings |
| `GET /seat-requests/{seatRequest}` | 4.7 Seat requests and bookings |
| `PATCH /seat-requests/{seatRequest}` | 4.7 Seat requests and bookings |
| `PATCH /seat-requests/{seatRequest}/availability` | 4.7 Seat requests and bookings |
| `DELETE /seat-requests/{seatRequest}` | 4.7 Seat requests and bookings |
| `DELETE /seat-requests/{seatRequest}/waitlist/{weekday}` | 4.7 Seat requests and bookings |
| `POST /seat-requests/{seatRequest}/pickup-request` | 4.7 Seat requests and bookings |
| `GET /driver/pickup-requests` | 4.8 Pickup points |
| `POST /driver/pickup-requests/{pickupRequest}/approve` | 4.8 Pickup points |
| `POST /driver/pickup-requests/{pickupRequest}/reject` | 4.8 Pickup points |
| `POST /driver/pickup-requests/{pickupRequest}/suggest-alternative` | 4.8 Pickup points |
| `POST /groups/{group}/pickup-request` | 4.8 Pickup points |
| `GET /pickup-requests` | 4.8 Pickup points |
| `POST /pickup-requests/{pickupRequest}/accept-alternative` | 4.8 Pickup points |
| `POST /pickup-requests/{pickupRequest}/keep-current` | 4.8 Pickup points |
| `GET /trips/{trip}` | 4.9 Live trip |
| `GET /bookings/{booking}/end-early-preview` | 4.9 Live trip |
| `GET /driver/trips/{trip}/plan` | 4.9 Live trip |
| `GET /trips/{trip}/running-late-preview` | 4.9 Live trip |
| `POST /trips/{trip}/running-late` | 4.9 Live trip |
| `POST /trips/{trip}/cash` | 4.9 Live trip |
| `POST /trips/{trip}/wait-timers/{booking}/extend` | 4.9 Live trip |
| `POST /trips/{trip}/live-activity` | 4.9 Live trip |
| `DELETE /trips/{trip}/live-activity` | 4.9 Live trip |
| `GET /trips/{trip}/attendance` | 4.9 Live trip |
| `POST /trips/{trip}/cancel-active` | 4.9 Live trip |
| `POST /trips/{trip}/check-in` | 4.9 Live trip |
| `POST /trips/{trip}/complete` | 4.9 Live trip |
| `GET /trips/{trip}/location` | 4.9 Live trip |
| `POST /trips/{trip}/location` | 4.9 Live trip |
| `POST /trips/{trip}/no-show` | 4.9 Live trip |
| `POST /trips/{trip}/drop-off` | 4.9 Live trip |
| `POST /trips/{trip}/still-driving` | 4.9 Live trip |
| `PATCH /trips/{trip}/receive-requests` | 4.9 Live trip |
| `POST /bookings/{booking}/end-early` | 4.9 Live trip |
| `POST /bookings/{booking}/exit-without-fee` | 4.9 Live trip |
| `POST /bookings/{booking}/seen` | 4.11 Home aggregates |
| `POST /bookings/{booking}/early-drop` | 4.9 Live trip |
| `GET /bookings/{booking}/alternatives` | 4.9 Live trip |
| `POST /trips/{trip}/start` | 4.9 Live trip |
| `POST /trips/{trip}/status` | 4.9 Live trip |
| `GET /trips/{trip}/wait-timers` | 4.9 Live trip |
| `POST /trips/{trip}/wait-timers` | 4.9 Live trip |
| `GET /groups` | 4.10 Groups |
| `GET /groups/{group}` | 4.10 Groups |
| `GET /groups/{group}/absences` | 4.10 Groups |
| `POST /groups/{group}/absences` | 4.10 Groups |
| `DELETE /groups/{group}/absences/{absence}` | 4.10 Groups |
| `GET /groups/{group}/leave-preview` | 4.10 Groups |
| `POST /groups/{group}/leave` | 4.10 Groups |
| `GET /groups/{group}/members` | 4.10 Groups |
| `GET /driver/home` | 4.11 Home aggregates |
| `GET /driver/drives` | 4.11 Home aggregates |
| `GET /driver/drives/today` | 4.11 Home aggregates |
| `GET /driver/drives/week` | 4.11 Home aggregates |
| `GET /home` | 4.11 Home aggregates |
| `GET /rides/overview` | 4.11 Home aggregates |
| `POST /undo/{token}` | 1.13 Undo |
| `GET /ratings/pending` | 4.13 Ratings |
| `GET /ratings/about-me` | 4.13 Ratings |
| `GET /ratings/tags` | 4.13 Ratings |
| `POST /ratings/{rating}/report` | 4.13 Ratings |
| `GET /commutes/{commute}/reviews` | 4.13 Ratings |
| `GET /ratings/mine` | 4.13 Ratings |
| `POST /bookings/{booking}/rating` | 4.13 Ratings |
| `POST /bookings/{booking}/rating-prompt/dismiss` | 4.11 Home aggregates |
| `PATCH /ratings/{rating}` | 4.13 Ratings |
| `GET /incidents` | 4.12 Safety |
| `POST /incidents` | 4.12 Safety |
| `GET /incidents/{incident}` | 4.12 Safety |
| `POST /incidents/{incident}/appeal` | 4.12 Safety |
| `GET /incidents/{incident}/evidence` | 4.12 Safety |
| `POST /incidents/{incident}/evidence` | 4.12 Safety |
| `GET /safety/blocked-users` | 4.12 Safety |
| `GET /safety/blocked-users/preview` | 4.12 Safety |
| `POST /safety/blocked-users` | 4.12 Safety |
| `DELETE /safety/blocked-users/{user}` | 4.12 Safety |
| `GET /safety/emergency-contacts` | 4.12 Safety |
| `POST /safety/emergency-contacts` | 4.12 Safety |
| `PATCH /safety/emergency-contacts/{contact}` | 4.12 Safety |
| `DELETE /safety/emergency-contacts/{contact}` | 4.12 Safety |
| `PUT /safety/auto-share` | 4.12 Safety |
| `GET /safety/live-shares` | 4.12 Safety |
| `POST /testing/driver/approve` | 4.17 Testing (staging only) |
| `POST /testing/demand/build-trips` | 4.17 Testing (staging only) |
| `POST /testing/attendance/evening-check/run` | 4.17 Testing (staging only) |
| `POST /testing/trips/{trip}/leave-reminders/run` | 4.17 Testing (staging only) |
| `POST /testing/clock/plate-day` | 4.17 Testing (staging only) |
| `POST /testing/debt/entries/{entry}/appeal/decide` | 4.17 Testing (staging only) |
| `POST /testing/commutes/linked-pair` | 4.17 Testing (staging only) |
| `DELETE /testing/account` | 4.17 Testing (staging only) |
| `POST /testing/trips/{trip}/departure` | 4.17 Testing (staging only) |
| `POST /testing/trips/{trip}/position` | 4.17 Testing (staging only) |
| `POST /testing/driver/vehicles/{vehicle}/approve` | 4.17 Testing (staging only) |
| `POST /testing/driver/vehicles/{vehicle}/reject` | 4.17 Testing (staging only) |
| `POST /testing/debt/payments/{payment}/confirm` | 4.17 Testing (staging only) |
| `POST /testing/debt/payments/{payment}/reject` | 4.17 Testing (staging only) |
| `POST /testing/debt/deadline` | 4.17 Testing (staging only) |
| `POST /testing/debt/age` | 4.17 Testing (staging only) |
| `POST /testing/trips/{trip}/wait-timers/expire` | 4.17 Testing (staging only) |
| `POST /testing/driver/suspend` | 4.17 Testing (staging only) |
| `POST /testing/driver/reinstate` | 4.17 Testing (staging only) |
| `POST /testing/driver/documents/{key}/expiry` | 4.17 Testing (staging only) |
| `POST /testing/bookings/{booking}/age` | 4.17 Testing (staging only) |
| `POST /testing/jobs/{name}/run` | 4.17 Testing (staging only) |
| `POST /testing/attendance` | 4.17 Testing (staging only) |
| `POST /testing/reliability/appeals/{appeal}/decide` | 4.17 Testing (staging only) |
| `POST /testing/reliability/reset` | 4.17 Testing (staging only) |
| `POST /testing/reliability/events/{event}/age` | 4.17 Testing (staging only) |
| `POST /testing/reliability/events` | 4.17 Testing (staging only) |
| `POST /testing/ratings/reports/{report}/decide` | 4.17 Testing (staging only) |
| `DELETE /testing/driver/vehicles/{vehicle}` | 4.17 Testing (staging only) |
| `POST /testing/seat-offers/{offer}/close` | 4.17 Testing (staging only) |
| `POST /testing/seat-offers/{offer}/widen-now` | 4.17 Testing (staging only) |
| `POST /testing/swaps/{swap}/age` | 4.17 Testing (staging only) |
| `POST /testing/undo/{token}/expire` | 4.17 Testing (staging only) |
| `POST /testing/places/build-popular` | 4.17 Testing (staging only) |
| `POST /testing/commute-demands/{demand}/expire` | 4.17 Testing (staging only) |
| `POST /testing/bookings/{booking}/dispute/decide` | 4.17 Testing (staging only) |
| `POST /testing/incidents/{incident}/decide` | 4.17 Testing (staging only) |
| `POST /testing/incidents/{incident}/age` | 4.17 Testing (staging only) |
| `POST /testing/account/suspension/appeal/decide` | 4.17 Testing (staging only) |
| `POST /testing/account/suspension/age` | 4.17 Testing (staging only) |
| `POST /testing/account/ban` | 4.17 Testing (staging only) |
| `POST /testing/bookings/{booking}/rating-prompt` | 4.17 Testing (staging only) |
| `GET /testing/rating-prompt` | 4.17 Testing (staging only) |
| `POST /testing/realtime/account-banned` | 4.17 Testing (staging only) |
| `GET /testing/safety/auto-share/messages` | 4.17 Testing (staging only) |
| `GET /testing/safety/contact-messages` | 4.17 Testing (staging only) |
| `POST /testing/faults` | 4.17 Testing (staging only) |
| `GET /testing/faults` | 4.17 Testing (staging only) |
| `DELETE /testing/faults` | 4.17 Testing (staging only) |
| `POST /testing/rate-limit` | 4.17 Testing (staging only) |
| `POST /testing/otp/expire` | 4.17 Testing (staging only) |
| `POST /testing/otp/unlock` | 4.17 Testing (staging only) |
| `POST /testing/session/revoke` | 4.17 Testing (staging only) |
| `POST /testing/reset` | 4.17 Testing (staging only) |
| `POST /testing/seed/past-bookings` | 4.17 Testing (staging only) |
| `POST /testing/seat-requests/{seatRequest}/age` | 4.17 Testing (staging only) |
| `POST /testing/debt/seed` | 4.17 Testing (staging only) |
| `POST /testing/credits` | 4.17 Testing (staging only) |
| `POST /testing/bookings/{booking}/fields` | 4.17 Testing (staging only) |
| `PUT /testing/content/{key}` | 4.17 Testing (staging only) |
| `DELETE /testing/content/{key}` | 4.17 Testing (staging only) |
| `POST /testing/trips/{trip}/location/age` | 4.17 Testing (staging only) |
| `POST /testing/push` | 4.17 Testing (staging only) |
| `POST /testing/change-proposals/{proposal}/deadline` | 4.17 Testing (staging only) |
| `POST /testing/change-proposals/{proposal}/effective` | 4.17 Testing (staging only) |
| `POST /testing/seat-requests/{seatRequest}/close` | 4.17 Testing (staging only) |
| `POST /testing/seat-requests/{seatRequest}/expire-now` | 4.17 Testing (staging only) |
| `POST /testing/trips/{trip}/cancel-by-platform` | 4.17 Testing (staging only) |
| `POST /testing/commutes/{commute}/pause/apply-now` | 4.17 Testing (staging only) |
| `POST /testing/driver/application/state` | 4.17 Testing (staging only) |
| `POST /testing/driver/blocker` | 4.17 Testing (staging only) |
| `DELETE /testing/driver/blocker` | 4.17 Testing (staging only) |
| `POST /testing/notifications` | 4.17 Testing (staging only) |
| `GET /testing/push-log` | 4.17 Testing (staging only) |
| `PATCH /testing/account/fields` | 4.17 Testing (staging only) |
| `DELETE /safety/live-shares/{share}` | 4.12 Safety |
| `POST /trips/{trip}/live-share` | 4.12 Safety |
| `POST /sos` | 4.12 Safety |
| `POST /sos/{sos}/cancel` | 4.12 Safety |
| `GET /content/{key}` | 4.18 Content |
| `GET /support/contact` | 4.18 Content |
| `GET /app/version` | 4.19 App version |
| `GET /support/chat` | 4.20 Support chat |
| `POST /support/chat/messages` | 4.20 Support chat |
| `POST /support/chat/read` | 4.20 Support chat |
| `GET /notifications` | 4.14 Notifications |
| `PATCH /notifications/read` | 4.14 Notifications |
| `DELETE /notifications` | 4.14 Notifications |
| `GET /notifications/preferences` | 4.14 Notifications |
| `PATCH /notifications/preferences` | 4.14 Notifications |
| `GET /bookings/{booking}/call` | 4.15 Trip chat |
| `GET /bookings/{booking}/messages` | 4.15 Trip chat |
| `POST /bookings/{booking}/messages` | 4.15 Trip chat |
| `GET /seat-requests/{seatRequest}/messages` | 4.15 Trip chat |
| `POST /seat-requests/{seatRequest}/messages` | 4.15 Trip chat |
| `POST /bookings/{booking}/typing` | 4.15 Trip chat |
| `POST /seat-requests/{seatRequest}/typing` | 4.15 Trip chat |
| `POST /messages/{message}/report` | 4.15 Trip chat |
| `GET /chat/quick-replies` | 4.15 Trip chat |

One route is deliberately **not** in this index and **not** in the OpenAPI document: `/s/{token}`,
the page a trusted contact opens. It is not under `/v1`, it takes no auth token, and it returns HTML
rather than the envelope — a web page for a person, not an endpoint for the app. You never call it;
you hand the URL the server gives you to the operating system's share sheet. See 4.12.

## 4.1 Auth and session

> Proving a phone number and keeping a session alive. Every other chapter assumes you have a token from here.
>
> **Screens** 1 · 5 · 6 · **Shapes** `session`, at the end of this chapter

#### `POST /auth/otp/request` — public

Send a code. **This is also registration** — a number nobody has used before gets an account on verify, so there is no separate register call.

**Request:** `phone` (any Egyptian format; Arabic-Indic digits are normalised), `purpose`
(`authentication` — the only accepted value; `pin_reset` is gone and now returns `422`),
`device.publicId` (a stable id you generate and keep),
`device.platform` (`ios`/`android`), `device.model`, `device.osVersion`, `device.appVersion`.

| Response field | Meaning |
|---|---|
| `challengeId` | Pass this back to `/verify`. Not a secret, but single-purpose. |
| `expiresInSeconds` | How long the code is valid (300 today, tunable). Show a countdown. |
| `resendAvailableInSeconds` | Do not enable "resend" before this elapses — it will 429. |
| `maskedPhone` | `+2010****678`. Safe to display; confirms we read the number they meant. |

🔒 **The OTP lock (AUTH-07, AUTH-08).** A code lives **5 minutes** and takes **3 wrong tries**. The
third wrong code locks **the number** for **5 minutes** — on every challenge, so a new code does not
reset it. While locked, both `/request` and `/verify` answer **`429 AUTH_OTP_LOCKED`** with
`Retry-After` and `error.fields.lockedUntil` (one UTC instant):

```json
{ "success": false, "error": { "code": "AUTH_OTP_LOCKED",
  "message": "Too many incorrect codes. You can try again in a few minutes.",
  "fields": { "lockedUntil": ["2026-11-01T18:05:00Z"] } } }
```

Show a countdown to `lockedUntil` and disable both "verify" and "resend" until it passes. All three
numbers are admin settings, so read them from the response, never hard-code them.

📨 **How the code arrives.** In production the code goes out through Akedly: on **WhatsApp** first,
then SMS if WhatsApp fails. Say "We sent a code to your WhatsApp or by SMS", not "SMS" alone. The
request, the response and the codes are unchanged; the provider's own limit on a number also answers
`429 TOO_MANY_REQUESTS` with `Retry-After`, and a send it refuses or cannot make answers
`503 AUTH_OTP_DELIVERY_FAILED` as before.

#### `POST /auth/otp/verify` — public

| Response field | Meaning |
|---|---|
| `accountState` | `NEW` (just created) or `EXISTING`. Drives whether you show onboarding. |
| `nextStep` | **The screen to go to next**, decided by the server. Exactly five values: `PHONE_OTP`, `RESTRICTED_ACCOUNT`, `BASIC_PROFILE`, `ROLE_SELECTION`, `HOME` — in that order of precedence, explained in 2.1. Follow it rather than deciding yourself; it accounts for restriction and half-finished profiles you cannot see. `ROLE_SELECTION` once the profile is saved and no role is chosen, see 2.1. 🔴 Verification is **not** one of them — it is a per-endpoint gate on the DRIVER surface, not a sign-up step. |
| `pinLength` | How many digits your local PIN entry should take (currently 4). Configurable server-side; do not hard-code. |
| `session` | See 4.1. |
| `user` | See 4.2. |
| `device` | See 4.2. |

#### `POST /auth/session/refresh` — public

**Request:** `refreshToken`.

Returns `session` and `nextStep`. **The old refresh token is dead the moment this succeeds.**
See 1.2 for why reuse revokes everything.

#### `GET /auth/me` — signed-in

Returns `user`, `device`, `nextStep`. **Reachable while suspended on purpose** — this is how the
app learns it is suspended. Call it on cold start.

#### `POST /auth/logout` — signed-in

Returns `{"revoked": true}`. Revokes this device's session only.

---


#### The `session` shape

| Field | Meaning |
|---|---|
| `accessToken` | Bearer token, 15 minutes. |
| `refreshToken` | 60 days, **single use**. |
| `accessExpiresAt` / `refreshExpiresAt` | UTC instants. Refresh a little before the first rather than waiting for a 401. |

## 4.2 Account, devices, consents

> The account itself: the profile, the role step, signed-in devices, consents and the restricted-account state.
>
> **Screens** 7 · 8 · 21 · 27 · 35 · **Shapes** `user`, `device` and `stats`, at the end of this chapter

#### `GET /account/devices` — signed-in, paginated

An array of `device` (4.2). `isCurrent` marks the one you are calling from.

#### `DELETE /account/devices/{device}/session` — signed-in

Returns `{"revoked": true}`. **Stays reachable while suspended**: revoking a stolen phone must not
depend on account standing.

#### `PATCH /account/devices/current/security` — signed-in

**Request:** `hasLocalPin`, `biometricEnabled`, `pushToken`.

🔒 `hasLocalPin` is a **flag, not a value**. Never send the PIN itself; there is no field for it
and there never will be. `pushToken` is stored encrypted.

#### `GET /account/deletion` — signed-in

May she delete her account now (F1-4, PROF-31)? Call it when the "Delete account" screen opens, so
the blocked message shows **before** she confirms.

```json
{ "canDelete": false, "debtPiastres": 4500,
  "tripsInFeeWindow": [ { "bookingId": "01…", "tripId": "01…", "role": "passenger", "departureAt": "2026-11-02T05:30:00+00:00" } ] }
```

- `debtPiastres` — what she owes on **both** sides (passenger fees + driver commission). > 0 → "Pay
  it first" with a link to the Payments screen.
- `tripsInFeeWindow` — trips whose cancellation would cost a fee: as a passenger, a seat leaving in
  under 12 h; as a driver (`role: "driver"`), a booked seat on her commute leaving in under 16 h, or a
  trip already moving. → "After your trip at 07:30". Trips further out do **not** block — deleting
  cancels them for free.

#### `DELETE /account` — signed-in

Deletes it. **Reachable while suspended** (nobody may be trapped in an account). No body.
Returns `{"deleted": true}` — then sign out locally; every session is already revoked.

| Refusal | When |
|---|---|
| `409 ACCOUNT_HAS_DEBT` | She owes money. `error.fields.debtPiastres`. |
| `409 ACCOUNT_HAS_TRIP_IN_FEE_WINDOW` | A trip inside the fee window. `error.fields.bookingIds`. |

What happens: her upcoming seats are cancelled (seat to the waiting list, driver told, no fee); her
commutes are archived (every rider told, no fee); pending seat requests and saved requests close;
every session ends; name, photo, email, birth date, saved places, saved searches and trusted contacts
are removed and the number is freed — **she can sign up again with the same number** as a new
account. Trips, payments, ratings and reports stay, attached to nobody. It is immediate:
`PENDING_DELETION` stays unused until the grace period is decided (Q-055).

🌐 **Web page for Google Play:** `{host}/delete-account` — phone → SMS code → delete, same rules.
Put this URL in the Play Console data-safety form.

#### `GET /account/consents` · `POST /account/consents` — signed-in

| Response field | Meaning |
|---|---|
| `currentVersions` | The version of each document in force right now, e.g. `{"terms": "1.0", "privacy": "1.0"}`. |
| `outstanding` | Which consents this person has **not** accepted at the current version. Non-empty means you must show the acceptance screen — bumping a version makes everyone's consent stale again, which is the whole reason we store a version rather than a boolean. |

| `biometric` | `{ version, acceptedAt }` — the consent behind the selfie checkbox. `acceptedAt` is `null` until she ticks it at the current version. |

**POST request:** optional `type`. Omitted, `terms` or `privacy`: records terms and privacy at their
current versions. `biometric`: records the biometric consent (the selfie checkbox) at its current
version, which follows the privacy version. Anything else is a `422`. No `version` is sent — the
server records the one in force.

> ⚠️ `biometric` is an interim type (2026-11-14): the product rules name a consent checkbox but no
> consent type. The name may change once they do.

#### `PUT /account/profile/basic` — signed-in, active account

**Request:**

| Field | | Values |
|---|---|---|
| `fullName` | **required unless you send `firstName`** | Arabic or Latin letters; spaces, `-`, `'`, `.` allowed; at least one letter. Length bounds are a platform setting. |
| `firstName` | **required unless you send `fullName`** | ✅ **The design collects two fields, and this is the one.** Also what other members see — your screen says so: *"Only your first name and photo are shown to other members."* |
| `lastName` | optional | Optional **even when sending `firstName`**, because a single name is a real name: somebody called only `Sara` must be able to finish signing up. |
| `gender` | required | 🔒 **Locked after sign-up** (P-43): a different `gender` or `dateOfBirth` on an account that has them answers `422 FIELD_LOCKED`; only the name changes here, the rest through Help. `woman` · `man` (AUTH-10). 🔒 Returned only to her own account (`user.gender`); never about anybody else. 🔴 **`prefer_not_to_say` is now a `422`** (F1-2). Accounts that already hold it keep working, but they are **not** women for the women-only rule: a seat request on a women-only commute answers `403 SEAT_REQUEST_WOMEN_ONLY` with **`error.fields.reason: ["GENDER_NOT_SET"]`**. On that reason, show the Woman / Man picker and send this endpoint again with the same name and the new `gender` (omit `registeredRole`). Nothing maps the old value to either answer for her. |
| `registeredRole` | **optional** | `driver` · `passenger` · `both`. 🔴 Was required. Send it to finish in one step and go straight to `HOME`; omit it and the response answers `nextStep: ROLE_SELECTION`, which you satisfy with `POST /account/initial-role`. Both paths are supported — nothing breaks if you keep sending it. |
| `dateOfBirth` | optional | **`YYYY-MM-DD`** only. Must make the person at least the minimum age (18 today — a platform setting, do not hard-code it) and no more than 120. |
| `publicFirstName` | optional | Up to 50 characters. Defaults to the first word of `fullName`. |
| `preferredLanguage` | optional | `ar` · `en` |
| `orgType` | optional | `work` · `university` · `school` |
| `organizationId` | optional | A 26-character organisation id. |

All values are **lower-case** in the request; the response returns statuses upper-case (see 4.2).
Idempotent — sending it again overwrites rather than failing.

Returns `user` and `nextStep`. See screen 7 above: the split-name question is open.

#### `POST /account/initial-role` — signed-in, active account, profile complete

The last step of onboarding. **Request:** `role` — `passenger` · `driver` · `both`.

**Safe to send again.** Enrolling twice is the same as enrolling once, so a retry after a dropped
connection needs no special handling — it will not create duplicate capabilities or move the
original timestamp.

Returns `user` (with `capabilities` filled in) and `nextStep`, which is `HOME` once this succeeds.

| Choosing | You get | Where to start |
|---|---|---|
| `passenger` | `["PASSENGER"]` | Passenger home |
| `driver` | `["DRIVER"]` | Driver walkthrough, then driver home |
| `both` | `["PASSENGER", "DRIVER"]` | **Passenger** home. The driver walkthrough runs the first time the driver side is opened, not now. |

> 🔒 **This is not driver approval.** Choosing `driver` records what the person came for and opens
> the driver surface so they can apply. Publishing a commute still needs an approved driver profile
> and a verified vehicle — see 4.4. Never treat a successful call here as permission to drive.

Calling this before the profile is complete answers `403`; finish `PUT /account/profile/basic`
first.

#### `POST /account/capabilities/driver` — signed-in, active account, profile complete

**"Become a Driver"** on an account that signed up as a passenger (F1-7, F2-10). No body, **no OTP**.

- Adds the `DRIVER` capability to the **same account** and answers `{ user }` with `capabilities`
  filled in. **Safe to send again** — a second call changes nothing.
- It does **not** change `registeredRole` (what she signed up for stays as history) and does **not**
  move `activeMode`: she stays on the home she is looking at. Switch her with `PATCH
  /account/preferences { activeMode: "driver" }` when she wants the driver side.
- On an account that never finished the role step it **is** the role step: `initialRoleSelected`
  becomes `true` with `registeredRole: driver`.
- 🔒 Same caution as above: this is not approval to drive. Publishing still needs the driver
  application, the car review and `government_id`.

#### `GET /account/onboarding-state` — signed-in

Where an interrupted sign-up resumes. **Safe to call at launch**, before anything else is known,
and reachable **while suspended** — it is how the app learns it is restricted.

| Field | Means |
|---|---|
| `nextStep` | **The field to act on.** Computed by the same router as sign-in and refresh, so the three can never disagree. |
| `profileComplete` | Whether name and gender are saved. |
| `initialRoleSelected` | Whether the role step is done. Do not infer this from `capabilities` being empty. |
| `capabilities` | `["PASSENGER"]`, `["DRIVER"]`, both, or empty. |
| `onboardingSeen` | Whether the three intro slides were shown on any device. |
| `driverWalkthroughSeen` | Whether the driver walkthrough was shown. |
| `activeMode` | `passenger` · `driver` · `null` — which home was last open. |

The booleans are there so a screen can explain itself ("we kept your name"). Do not recombine them
into your own routing rule — `nextStep` already is that rule, and it accounts for restriction
states you cannot see.

#### `PATCH /account/preferences` — signed-in

UI state kept across devices. Every field is optional; send only what changed.

| Field | Values |
|---|---|
| `activeMode` | `passenger` · `driver` — which home to open next launch. |
| `onboardingSeen` | `true` once the intro slides have been shown. |
| `driverWalkthroughSeen` | `true` once the driver walkthrough has been shown. |
| `language` | `ar` · `en` — used for **notifications we send you**. The language of a *response* always follows that request's `Accept-Language` header instead. |
| `theme` | `light` · `dark` · `system` |

**Answer:** the preferences plus **`publishedCommutesCount`** — how many of the caller's commutes are
published right now (`0` for a passenger). Switching both ways is free, no OTP. When a driver switches
to `passenger` and this is above zero, remind him: **his published commutes keep running, and his
passengers keep expecting him, until he pauses them** (F2-10).

> 🔒 **This grants nothing.** `activeMode` picks a screen, not a permission. Setting it to `driver`
> without the driver capability stores the preference and every driver action is still refused —
> capability is checked on each protected request, never taken from a client flag.

The two `...Seen` flags are **one-way**. Sending `true` records the first time only, and sending
`false` does not clear them: the stored date is what tells support whether somebody had seen the
safety explanation before a given trip. Re-showing a walkthrough is a support action.

#### `GET /account/ride-rules` · `PUT /account/ride-rules` — signed-in

The driver's usual ride rules (D-31): `{whoCanRide: everyone|women_only, noSmoking, acOn, quiet, smallBags}`. They
fill every **new** trip; a trip's own rules are on the trip. `PUT` takes any of the five and answers the saved set.
`women_only` only for a driver whose ID says woman: `422 WOMEN_ONLY_NOT_ALLOWED` otherwise.

#### `GET /account/comfort-preferences` · `PATCH /account/comfort-preferences` — signed-in

The comfort chips you want remembered, so a passenger does not re-tick them on every search. **One
screen whose content changes with the active mode**, so the `GET` returns **both** modes in one
call and you can switch without a round trip.

```
GET  → { passenger: { chosen: true,  rules: ["nonsmoking","quiet"] },
         driver:    { chosen: false, rules: [] } }

PATCH  { mode: "passenger", rules: ["quiet", "nonsmoking"] }
     → the same both-modes shape back
```

| Field | Values |
|---|---|
| `mode` | `passenger` · `driver` — **required.** |
| `rules[]` | `nonsmoking` · `quiet` · `ac` · `nofood` · `luggage` · `front` · `music`. **Replaces** the saved list. |
| `chosen` | Whether she has ever answered for that mode. |

🔴 **These are the same six chips a commute offers and a search already accepts** — the exact values
you pass as `requiredRules` on `GET /search/commutes`, and the exact values a driver sets as the
rules on her own commute. That is the point: a saved list can be handed straight to a search with no
translation.

🔴 **`chosen: false` and `chosen: true, rules: []` are different, and the difference matters.** The
first is "never answered" — do not send it to a search. The second is "none of them", a real answer
she gave. Send `rules: []` to record that, or to clear a saved list.

*(This is a boolean rather than `null` vs `[]` on purpose: those two are one `?.` apart and read the
same in most languages, so the distinction would have been lost in the first client that touched
it.)*

**The same chip means opposite things in each mode**, which is why `mode` is required: as a
**passenger** you are saying what you would like, as a **driver** what your car offers.

> 🔒 **Saving a default filters nothing.** Your chips reach the matcher as `requiredRules`, where
> they are a **soft score** (`score.comfort`) and never an exclusion — a commute offering none of
> them is still returned, just lower. A test holds this. Do not tell somebody a commute was hidden
> because of a comfort chip.

**Reading never creates anything**, so a `GET` from somebody who has never opened the screen returns
two nulls.

#### `GET /users/{user}/public-profile` — active, profile complete

Another member's profile, as somebody who has never met her sees it. This is what a passenger opens
to check out the driver she is about to ride with.

| Field | Means |
|---|---|
| `id` · `publicFirstName` | 🔒 **The public handle, never the full name.** |
| `avatarPath` | The approved identity photo, or **`null`** — which is the normal case. Draw initials from `publicFirstName` when it is null. A photo only exists after a **driver's** identity is approved; a passenger-only account never has one. |
| `joinedMonth` | `YYYY-MM`. Month precision on purpose — see the note on reviews. |
| `trustLevel` · `verifiedLevels[]` | As in the `person` shape (**5**). |
| `isVerifiedDriver` | 🔴 **`true` only when a reviewer has actually approved her.** Applying is not approval, and this is the field a passenger uses to decide a stranger is safe. |
| `asPassenger` | `completedTrips`, `rating`, `onTimeRate`. |
| `asDriver` | The same three — **absent entirely** for somebody who does not drive, rather than zeroed. A `0` renders as a driver with a terrible record instead of a person who has never driven. Plus `onTimeMetricVersion` and `onTimeSampleSize`: **how** that percentage was computed and over how many runs. Two drivers at "88%" under different rules are not comparable, and 88% over nine runs is not the claim 88% over four hundred is — so do not render the figure as a confident badge without reading the sample size. Both are `null` on a rate computed before the rule was recorded. |
| `reviews` | `count`, and `items[]` — the five most recent, in the same shape as a commute's reviews: the reviewer's first name and a relative date. |

> 🔒 **What this never returns, for anybody:** full name, phone, email, date of birth, gender, any
> document or document path, staff notes, or any booking id. A test asserts each one separately.

**A suspended account answers `404`, and it is the same `404` as an id that never existed.** Do not
read anything into which you got — telling the two apart would make this an oracle for "this person
is suspended", which is nobody's business outside the safety team.

**No `area` field**, although the design's subtitle shows one (`Joined Mar 2025 · New Cairo`). The
only way to produce it today is to derive it from where she lives, and a district derived from
somebody's home address handed to a stranger who typed a user id is a rough answer to "where does
she live". If it is wanted, it should be a field she fills in and can leave blank.

#### `GET /users/{user}/avatar` — active, profile complete

**The image behind `avatarPath`.** This is the display-URL flow this file used to say was undecided.

Returns the JPEG inline (`image/jpeg`, `nosniff`, `Cache-Control: private, max-age=3600`), so you
can point an image view straight at it with your bearer token. **`404` means "draw initials"** — it
is the normal answer, not an error worth showing.

| You get a photo when | You get initials when |
|---|---|
| the person is an **approved driver** whose selfie a reviewer approved | everything else |

> 🔒 **A verified passenger still shows initials, and that is deliberate.** Many passengers verify
> their identity — it raises their trust level and some drivers ask for it — but her photo was
> collected to prove who she is to a reviewer, not to be published to strangers. Publishing it
> because she happened to verify would change what she handed it over for. A driver's photo is
> published because she is the one offering to put strangers in her car.
>
> 🔒 **There is no upload-photo endpoint, and will not be one.** The avatar is a consequence of an
> approved identity — which is exactly what makes it worth something to the passenger looking at
> it: the face on the profile is the face a human being checked against an ID. What you receive is a
> separate, re-encoded 256×256 image, never the identity document.

#### `GET /account/stats` — signed-in

The caller's **own** numbers only. See 4.2. **The profile screen in one payload (P-36)**, ETag/`304`
(1.14): besides `completedTripsAsPassenger`, `completedTripsAsDriver`, `ratingAsPassenger`,
`ratingAsDriver`, `onTimeRate`, `noShowCount`, `computedAt`, it carries `ridesCount`, `rating`,
`ridingSince` (`YYYY-MM` of her first finished ride, or `null`), `areaLabel` (her saved Home's area,
"New Cairo"), `warningsCount`, `ratingsCount`, `owedPiastres` ("Cash · nothing owed"), `watchingCount`
and `photo` (`{state: pending|approved|rejected, rejectionReason, url}` or `null`).

#### `GET /account/record` — signed-in

Her record (P-38), ETag/`304`: `{onTimeRate, window: 90, counts {rides, lateCancels, missedPickups,
lateAtPickup}, recent[] {id, date, kind, detail, status: counted|waived|removed|disputable, disputeBy,
hoursBefore, ordinal, driverFirstName, reason}, ladders {lateCancel, missedPickup, lateBoarding}}`.

- `hoursBefore` (int or `null`): on a late cancel, how many whole hours before the pickup she cancelled ("6 h before
  pickup"). `null` on other kinds.
- `ordinal` (int or `null`): which one of its kind this was in the current 90-day run ("your 1st in 90 days").
- `driverFirstName` (or `null`): the driver of that ride ("Nour filled the seat").
- `reason` (or `null`): why a `waived` or `removed` item stopped counting. `seat_refilled` (another rider took the
  seat), `trip_cancelled` (the day did not run), `overturned` (staff upheld her appeal) or `refunded` (overturned
  and the ride money returned). `null` on `counted` and `disputable` items.
- `ladders` replaces `ladder` (owner, 2026-11-30): one per kind, each `{priceExamplePiastres, steps[] {ordinal,
  kind: warning|fee, feePiastres}}` (five steps), priced on her last ride ("on an EGP 85 ride").
  `priceExamplePiastres` is `null` before her first ride. Dispute an item with `POST /account/warnings/{warning}/dispute` before `disputeBy`.

#### `GET` · `POST` · `DELETE /account/photo` — signed-in

Her profile photo (P-37, D-34). `POST` (multipart `photo`, an image up to 8 MB) answers `201`
`{state: pending, rejectionReason: null, url}`; YuGo checks it, usually within minutes, and a driver's
photo is checked against his verification selfie. Until it is `approved` others see initials; once
approved, a driver sees it on her request card (`rider.photoUrl`) and it is the person object's avatar
(`GET /users/{user}/avatar`). `GET` streams her own photo whatever its state. `DELETE` removes it.

#### `POST /account/phone/change` · `POST /account/phone/verify` — active account

Change the phone number (P-43). `change {phone}` sends a code to the **new** number and answers `201`
`{challengeId, expiresInSeconds, resendAvailableInSeconds, maskedPhone}`; `409 PHONE_TAKEN` when another
account has it. `verify {code}` answers the account (`user`) with the new `phone`. Wrong or expired codes
answer the sign-in OTP errors.

#### `GET /account/reliability` — signed-in

🔴 **Her own reliability standing, and every event behind it** (Feature 03 v5). v5 builds
enforcement on this number — a monthly admin review, a temporary suspension, a permanent ban — so
she has to be able to read it, and the reasons, **before** a review rather than after.

```
{ "asDriver":    { "score": 100, "events": [] },
  "asPassenger": { "score": 92,  "events": [ { "kind": "PASSENGER_CANCELLED_LATE", ... } ] },
  "windowDays": 90, "perfectScore": 100 }
```

| Field | Means |
|---|---|
| `asDriver` / `asPassenger` | **Two separate records.** One account is one person doing two things; a driver's cancellations never reach her passenger standing. |
| `score` | `0`–`perfectScore`, and **lower is worse**. Everybody starts at `perfectScore`: a new member has not failed anybody, and starting her at zero would make the number say she had. |
| `counts` | Over the last 90 days (D-37): `{onTime {done, of}, late, daysCancelled {count, noticeHours}, ridersLeftWaiting}`. `noticeHours` is how long before the drive the latest cancelled day was cancelled. No thresholds are sent. |
| `events[].weight` | 🔴 Now `full` · `light` (D-37): `light` when the event weighs less than the full weight of its kind ("Told riders 34 h before · counts lightly"); the number moved to `points`. |
| `events[].appeal` | Adds `state`, `reasonCode` and `answerBy` (the appeal date plus `reliability.appeal_answer_days`, 2). Filing takes `reasonCode` (`accident` · `breakdown` · `rider_late` · `other`) next to `reason`. |
| `events[]` | `id` · `kind` · `weight` · `points` · `occurredAt` · `bookingId` / `tripId` / `commuteId` · `cause` · `groupId` · `cancelReason` · `person` · `counts` · `reversedAt` · `canAppeal` · `appealsLeft` · `needsNewEvidence` · `appealBy` · `appealRefusal` · `appeal` · `evidence[]` · `fee`. At most 50 per role, newest first. |
| `id` | The event id — what the appeal and evidence calls take. |
| `cause` | Why a driver event happened: `cancelled_booking` · `replacement` (she took a replacement offer's passenger instead) · `cancelled_day` · `pause` · `commute_deleted` · `vehicle_replaced` · `active_trip_cancelled`. `null` on lateness and no-show events and on events recorded before 2026-11-14. |
| `groupId` | Shared by every event of **one act** — one pause, one vehicle replacement, one cancelled day, one stopped trip. Group rows on it to show "Paused commute · 5 bookings canceled". `null` on single events and older ones. |
| `cancelReason` | `breakdown` · `accident` · `emergency` · `other` — what she gave on `POST /trips/{trip}/cancel-active`. `null` elsewhere. |
| `minutesLate` · `stopLabel` | Set on `DRIVER_LATE`, `null` on every other kind: how many minutes late he was and the pickup it was measured at ("12 min late · By GPS at Rehab Gate 2"). `stopLabel` is `null` when the run had no pickup label; both are `null` on events recorded before 2026-12-05. |
| `noticeHours` | Set on the cancel kinds, `null` on the others (`DRIVER_CANCELLED_BOOKING` · `DRIVER_CANCELLED_DAY` · `DRIVER_DISPLACED_PASSENGER` · `PASSENGER_CANCELLED_LATE`): whole hours between the cancel and the departure ("Told riders 34 h before"). `null` on events recorded before 2026-12-05. |
| `person` | `{ userId, publicFirstName }` of the passenger concerned, on driver events with a booking. First name only (SAFE-18). `null` on passenger events. |
| `appeal` | `null`, or the **latest** appeal: `{ id, round (1|2), status: pending|approved|declined, appealedAt, decidedAt, declineReasonCode }`. `declineReasonCode` is a fixed list you translate: `not_enough_evidence` · `evidence_does_not_match` · `within_member_control` · `other`. |
| `canAppeal` · `appealRefusal` | Whether she may file now, and if not, why: `ALREADY_APPEALED` (one is pending) · `ALREADY_REVERSED` · `NO_APPEALS_LEFT` · `APPEAL_WINDOW_CLOSED` · `NEW_EVIDENCE_REQUIRED`. |
| `appealsLeft` | `2`, `1` or `0` (D-0021: one appeal, then one second appeal with new evidence, then final). |
| `needsNewEvidence` | `true` once a first appeal was declined: the second is refused until she uploads something new. |
| `appealBy` | When the window closes: 48 hours from the event appearing, then 48 hours from the decision (SAFE-11). `null` when nothing more can be filed. |
| `evidence[]` | `{ id, kind, purgeAfter, createdAt }` for what she attached. Metadata only: no path, no URL. |
| `fee` | `null`, or the cancellation fee charged for the same booking: `{ debtEntryId, amountPiastres, reversed }`. Driver events only. |
| `reversedReason` | Always `null`. Kept so older builds still parse; the reviewer's note is never sent. |
| `counts` | Whether this event still counts against the score. **Render a `counts: false` event struck through rather than hiding it** — that she appealed and won is the most favourable thing on her record. |
| `windowDays` | How far back the **score** looks. The events themselves are kept for ever. |

Event kinds today: `DRIVER_CANCELLED_BOOKING` · `DRIVER_CANCELLED_DAY` ·
`DRIVER_DISPLACED_PASSENGER` (one per passenger a pause or vehicle replacement displaced) ·
`DRIVER_ABANDONED_ACTIVE_TRIP` · `DRIVER_LATE_CAUSED_EXIT` · `DRIVER_LATE` (not set off 10 minutes
after departure, once per morning somebody booked) · `PASSENGER_NO_SHOW` · `PASSENGER_CANCELLED_LATE`
· `PASSENGER_LATE` (kept the car waiting, then boarded). **Expect new kinds**; show an unknown one as
a plain row.

The weights are the partners' (2026-10-31, Feature 03 X-3), points lost, each an admin setting:

| Event | Driver | Passenger |
|---|---|---|
| No-show (for the driver: the car never came) | −10 | −5 |
| Cancels < 10 h before departure | −5 | −2 |
| Cancels 10–16 h before | −3 | nothing |
| Cancels ≥ 16 h before | −1 | nothing |
| Late | −2 | −1 |
| Ends a trip already under way | −8 | — |

Each event's `weight` is the one in force **when it happened** — a later change never rewrites it.

> ⚠️ **Only a number for now: it suspends nobody and gates nothing** (decision D4). **Do not build a
> UI that implies a threshold** ("you are 8 points from suspension").
>
> 🔒 **There is no endpoint for anybody else's.** The number is a judgement, and the path takes no
> parameter at all. It is not on public profiles and v5 does not ask for it to be.
>
#### `POST /account/reliability/events/{event}/appeal` — signed-in

`{ "reason": "..." }`, required, 3–1000 characters.

Answers `{ reliabilityEventId, appealedAt, stillCounts, appeal, appealsLeft }`; `appeal` has the
shape described above.

🔴 **One appeal covers the fee and the score** (SAFE-11, 2026-11-14). When a reviewer approves it,
the event stops counting **and** the cancellation fee in `fee` is credited back; `fee.reversed`
turns `true`. There is nothing second to file. The older `POST /account/debt/entries/{entry}/appeal`
still works, and overturning a fee there now reverses its reliability event too — so the two can
never disagree.

⚠️ **`stillCounts` is `true` and that is not a bug — show it.** Filing changes nothing on its own:
the event keeps counting until a reviewer reverses it.

| | |
|---|---|
| Two rounds (D-0021) | A first appeal within 48 hours of the event appearing. If declined, **one second appeal** within 48 hours of the decision, and only after new evidence was uploaded. Then the decision is final. |
| Refusals | `422` with `error.fields.appeal`: `ALREADY_APPEALED` (one is waiting) · `ALREADY_REVERSED` · `APPEAL_WINDOW_CLOSED` · `NEW_EVIDENCE_REQUIRED` · `NO_APPEALS_LEFT`. Read `canAppeal` / `appealRefusal` on the event rather than trying the call. |
| Somebody else's event | `404`, never `403`. |
| The answer | `appeal_approved` or `appeal_declined` notification with `data.reliabilityEventId`. Re-read `GET /account/reliability` for `appeal.status`, `decidedAt` and `declineReasonCode`. An approved appeal leaves the event readable with `counts: false`. |
| 🔒 The reviewer's note | Never sent. She gets the outcome and a `declineReasonCode`. |
| An event with a `groupId` | Appealed with its whole group: filing here files the same appeal on every event in the group that can still be appealed. See the group calls below. |

#### `POST /account/reliability/events/{event}/evidence` — signed-in · multipart

**Request:** `kind` (`photo` · `screenshot` · `document`, use `document` for a receipt) and `file`
(jpeg, png or webp, up to **6 MB**). Answers `201` with `{ id, kind, purgeAfter, createdAt }`.

Upload **before** filing: the Appeal screen's tiles upload here, then submit calls the appeal. At
most 5 files per event (`422 INCIDENT_EVIDENCE_LIMIT_REACHED`). Accepted only while an appeal can
still be filed; otherwise `422` with `error.fields.appeal` naming why. What is attached comes back
in `events[].evidence` — there is no separate list call. Images only for now; audio is not accepted
here or on incident evidence.

#### `POST /account/reliability/groups/{groupId}/appeal` — signed-in

🔴 **A grouped act is appealed once.** Pausing a commute, deleting one or replacing the car cancels several
bookings and writes one event per passenger, all with the same `groupId`. Show them as one row and appeal them
here, with the same body as the single appeal: `{ "reason": "..." }`.

- It files the appeal on every event in the group that can still be appealed. One staff decision then applies to
  all of them: approved reverses every event and every fee, declined declines every one and opens the second round
  for all of them. One `appeal_approved` or `appeal_declined` notification, not one per event.
- Answers `{ groupId, events: [...] }`, the group's events as rows of `events[]`, each with its `appeal`.
- Refusals as for one event (`422` with `error.fields.appeal`), from the first event in the group. Read `canAppeal`
  and `appealRefusal` on any event of the group: they agree across the group.
- `groupId` in either case. A group that is not the caller's answers `404`.

#### `POST /account/reliability/groups/{groupId}/evidence` — signed-in · multipart

Same body and answer as the single evidence call. The file is added to every event in the group that still takes
evidence, so the second round's `NEW_EVIDENCE_REQUIRED` clears on all of them at once. Uploading to one event of a
group through `events/{event}/evidence` does the same.

**`cancellationRate` has been removed from `GET /account/stats`** — **if you read it, stop.** It was
published before anything computed it and answered `null` for every account from the day it shipped.
It is gone rather than computed: a single rate conflates a driver calling off a morning with a
passenger not turning up, which is the exact conflation the two scores above keep apart. This
endpoint is the measure that exists.

#### `POST /account/suspension/appeal` — signed-in, while suspended

🔴 **The Appeal button on the suspension banner (AUTH-19, D-0018, F1-3).** A suspension now keeps
her in the app: `nextStep` is `HOME`, `user.suspension.permanent` is `false`, her trips are
**read-only** (every `GET` works, every write answers `403 ACCOUNT_SUSPENDED`) and **every upcoming
seat was cancelled** when staff suspended her — inside the 12-hour lock too, no fee for anybody.
As a driver, every active commute was stopped (`operation: STOPPED`, `operationReason: account_suspended`); lifting the
hold gives none of it back, she resumes herself. Only a **permanent ban** keeps the full Account
restricted screen (`RESTRICTED_ACCOUNT`, `permanent: true`), with every endpoint behind
`account.active` closed, reads included. What stays open for a ban is what never needed an active
account: `GET /auth/me`, sign-out, devices, notifications, **reports** (`POST /incidents` and the rest
of 4.12's report routes), trusted contacts and **`GET /content/support_contact`** (4.18). The Restricted
screen's **Contact safety** can open the report form or show the support text from that page.

**Request:** `message` (required, 10–1000 characters, her side of it) and `evidence` (optional,
≤ 2000 — a description, a reference number). **Answer `201`:**

```json
{ "success": true, "data": { "id": "01J…", "attempt": 1, "status": "pending",
  "createdAt": "2026-11-01T18:00:00+00:00", "resolvedAt": null } }
```

| | |
|---|---|
| The rule | **One appeal within 48 hours** of the hold. If it is turned down (`upheld`), **one more, only with new `evidence`**, within 48 hours of that answer. Read `user.suspension.appeal` rather than counting yourself: `canAppeal`, `appealBy`, `needsNewEvidence`, `appeals[]`. |
| Refusals | `422` with `error.fields.appeal`: `APPEAL_PENDING` (one is waiting) · `EVIDENCE_REQUIRED` (second appeal without evidence) · `ALREADY_APPEALED` (both used) · `APPEAL_WINDOW_CLOSED` · `PERMANENT_BAN`. `404` when she is not suspended. |
| The answer | Staff decide on the Members page. `overturned` lifts the hold (she gets `account_reinstated`); `upheld` keeps it and opens the second window. |

#### `GET /account/warnings` · `POST /account/warnings/{warning}/dispute` — signed-in

The escalating warnings, their fees, and her appeal against one (PAY-20 → PAY-22, SAFE-11). **This
is a different mechanism from the reliability score above and you should present it as one.** The
score is an aggregate that routes to a monthly review; these are what a member is actually *told* —
"1st warning", then a fee with its amount.

**Three counters, never feeding each other** (decision B4). Each counts back only while events keep
coming less than **90 days** apart; ninety days with none starts it again at the first rung. Fees are
a share of the seat price the booking froze:

| `kind` | What it is | 1st | 2nd | 3rd | 4th | 5th+ |
|---|---|---|---|---|---|---|
| `NO_SHOW` | The driver recorded her as not there. | warning | 30 % | 50 % | 75 % | 100 % |
| `LATE_CANCEL` | She cancelled within **12 hours** of departure (or said "I can't make it" that late). | warning | 7.5 % | 12.5 % | 18.75 % | 25 % |
| `LATE_BOARDING` | She boarded after the 5-minute grace — `PICKED_UP`, **not** a no-show. | warning | warning | 10 % | 20 % | 25 % |
| `MISSED_COMMITMENT` | The old shared counter, before the split. History only; never written now. | | | | | |

| Field | Means |
|---|---|
| `ordinal` | Which rung this was — **what she was told at the time**, never recomputed. |
| `warningsBeforeFee` | Sent rather than hard-coded, so your copy stays true if the policy changes. |
| `feeEligible` · `feePiastres` | Whether this rung carries money, and how much — frozen when it was recorded. |
| `feeStatus` | `none` (a warning) · `pending` (a late cancel: charged at departure **unless somebody from the waiting list takes the seat**, then free) · `charged` (on her debt — see 4.16; it rides on her next trip) · `waived` · `reversed` (an appeal won after it was charged: credited back). |
| `appealBy` | 🔴 The last moment to appeal: **48 hours** after she was told. |
| `stillStands` | `false` once a reviewer overturned it. An overturned warning **stays listed** so she can show she was cleared, and stops counting. |
| `canDispute` | Once per warning, and only until `appealBy`. |
| `meta.standing` | How many of each kind still stand — **use this**, not a count of the page, because an overturned warning is listed and does not count. |

🔴 **A lateness is delivered after her drop-off, never during the trip.** v5 §10 is explicit, and the
reason is not politeness: the message would otherwise reach a woman sitting in the car beside the
people she kept waiting, with nowhere to go for the next forty minutes. So it is recorded at her
pickup and **does not appear in this list** until her journey ends. A no-show or a late cancel is told
as it happens — there is no journey to wait for.

The notifications carry `warningId` (the **appeal link**), `feePiastres` and `bookingId`: a warning
is `late_boarding_warning` / `missed_commitment_warning`; a rung with money is `no_show_fee`,
`late_boarding_fee` or `late_cancel_fee` (the late cancel's "unless your seat is taken"), then
`late_cancel_fee_charged` or `late_cancel_fee_waived` at departure.

🔒 **Raising an appeal does not pause the escalation**, but it does stop any suspension for debt
while staff decide (PAY-19). Staff decide in the dashboard: overturned → it stops counting and its
fee comes off her debt (or becomes a credit if she had paid — PAY-10). `POST` once per warning — a
second attempt answers `422` with `error.fields.dispute: ["ALREADY_DISPUTED"]`; after 48 hours,
`["APPEAL_WINDOW_CLOSED"]`.

> 🔒 Hers only. No parameter for whose warnings to read at any access level: a warning is an
> accusation, and somebody else's is a private record of a morning she let people down.

---


#### The `user` shape

| Field | Meaning |
|---|---|
| `id` | |
| `phone` / `phoneVerified` | 🔒 **Your own only.** Never present for anybody else. |
| `fullName` / `publicFirstName` | Same rule. |
| `profilePhotoPath` | Storage path, and **your own only**. ✅ The display flow is settled: fetch `GET /users/{user}/avatar`, which streams the image inline. Note this field is set as soon as your selfie is approved, while the **avatar endpoint publishes a photo only for an approved driver** — so a verified passenger has a path here and still shows initials to everybody, including herself. |
| `dateOfBirth` | Own only. There is no email on the account (Q-9). |
| `photo` | Her uploaded photo: `{state, rejectionReason, url}` or `null` (P-37). |
| `accountStatus` | `ACTIVE` · `SUSPENDED` · `PENDING_DELETION` · `DELETED`. `PENDING_DELETION` is reserved for the 30-day grace after a deletion request (not built yet); treat any value you do not know as "not active". |
| `suspensionReason` | Present only while suspended: **one sentence, already in the request's language**, saying why in general terms (e.g. "A safety report is under review, so new bookings are paused."). Show it as written. It is a category, never the note staff wrote, and never names anybody. |
| `suspension` | Present only while suspended: `caseNumber` (the reference the member quotes, e.g. `RF-482913`), `reasonCode` (`safety_report` · `identity_check` · `payment_issue` · `policy_breach` — for an icon or analytics, not for wording), `suspendedAt`, `reviewDueAt` (the promised "expected update" time — show it as a time, and keep showing it if it has passed rather than hiding it). `caseNumber` can be `null` only for an account suspended before holds were recorded. 🔴 **New (F1-3):** `permanent` — `false` for a suspension (stay in the app, show the banner with Appeal), `true` for a ban (`RESTRICTED_ACCOUNT`) — and `appeal`: `{canAppeal, appealBy, needsNewEvidence, appeals: [{id, attempt, status, createdAt, resolvedAt}]}`, see `POST /account/suspension/appeal`. |
| `profileStatus` | `NOT_STARTED` (signed in with a phone, basic profile not filled yet) · `BASIC_COMPLETE` (after `PUT /account/profile/basic` succeeds). **Until `BASIC_COMPLETE` the `active` tier refuses most endpoints** with `403 ACCOUNT_PROFILE_INCOMPLETE` — send the person to screen 7. *(An earlier version of this file said `PHONE_ONLY`; the API has always returned `NOT_STARTED`.)* |
| `capabilities[]` | 🔴 **What this account may actually do:** `["PASSENGER"]`, `["DRIVER"]`, both, or empty before the role step. **Drive your UI from this, not from `registeredRole`.** |
| `initialRoleSelected` | Whether the role step is done. Do not infer it from `capabilities` being empty — this is the field `nextStep` is derived from. |
| `registeredRole` | `passenger` · `driver` · `both` — **what they signed up as, which is history.** 🔴 It can legitimately disagree with `capabilities`: somebody who joined as a passenger and later added driving keeps `registeredRole: passenger` while holding both capabilities. Use it for analytics, never for deciding what to show. |
| `orgType` / `organizationId` | Their claimed workplace or university. |
| `preferredLanguage` | `ar` · `en`. |
| `trustLevel` | `0`–`4`, recomputed from the rows rather than incremented. |
| `gender` | `woman` · `man`, or `null` when she has not given one (including old `prefer_not_to_say` accounts). Her own only: 🔒 no endpoint returns another person's gender. |
| `canChooseWomenOnly` | `true` only for a woman: show the **Women-only** chip (demands, search) only when `true`. |
| `outstandingConsents[]` | Which consents are stale at the current version. Non-empty means show the acceptance screen. |

#### The `device` shape

| Field | Meaning |
|---|---|
| `id`, `platform`, `model`, `osVersion`, `appVersion` | As registered. |
| `isTrusted` | |
| `hasLocalPin` | 🔒 A **flag**. The server never sees the PIN's value. |
| `biometricEnabled` | |
| `lastSeenAt`, `revokedAt` | |
| `isCurrent` | The device you are calling from. Do not offer "revoke" on it without a confirmation. |

#### The `stats` shape

| Field | Meaning |
|---|---|
| `completedTripsAsPassenger` / `completedTripsAsDriver` | Counts. |
| `ratingAsPassenger` / `ratingAsDriver` | `null` until Phase 10. |
| `onTimeRate` | `0`–`100`, or `null` when not yet computed. ⚠️ `cancellationRate` used to sit here and has been **removed** — it was never computed; use `GET /account/reliability` (4.x). |
| `noShowCount` | |
| `computedAt` | When these were last recalculated. `null` means never. |

🔴 **Every rate is `null` rather than `0` when it has not been computed.** Rendering 0% would tell
a brand-new member they are unreliable.

## 4.3 Verification

> Submitting identity evidence and reading back what was approved. A gate on other chapters, not a step in sign-up.
>
> **Screens** 15 · 30 · **Shapes** —

#### `GET /account/verifications` — signed-in

The Verification Centre read model. Also powers the home banner. 🔴 **Empty for a passenger-only account** (PROF-12, D-0012, F2-8): `{"level": 0, "of": 0, "percentage": 0, "rows": []}` — passengers never verify, so do not show the Centre or a verification entry in her menu. It fills once she adds the driver capability.

| Response field | Meaning |
|---|---|
| `level` | How many levels are approved right now. |
| `of` | How many there are in total. |
| `percentage` | `level / of` rounded. Use it directly rather than recomputing — we round the same way everywhere, and the home banner reads the same numbers. |
| `rows[]` | One per level, in display order. |

Each row:

| Field | Meaning |
|---|---|
| `type` | `phone`, `government_id`, `selfie`, `organization`. |
| `state` | `VERIFIED` · `REQUIRED` (not started) · `UNDER_REVIEW` · `ACTION_NEEDED`. |
| `actionNeededReason` | **The reviewer's own words**, when the state is `ACTION_NEEDED`. Show it verbatim — the server refuses to record a decision without one, so it is never empty when it matters. |
| `expectedReviewMinutes` | What to promise while waiting. **A target, not a guarantee** — nothing alerts if the queue runs past it. |
| `attemptsRemaining` | Submissions left before the level locks and needs an admin to reopen it. Warn at 1. |
| `expiresAt` | For a document with an expiry; `null` when it does not expire. An expired level stops counting towards `level`, so a badge can disappear without anybody doing anything. |

#### `POST /account/verifications/{type}/documents` — active, profile complete

**Request:** `kind` (which side or type of document), `file` (jpeg/jpg/png/webp), and `expiresAt` (`YYYY-MM-DD`,
optional): the paper's end date, typed by him (D-08). Send it for the national ID and the driving licence. The reviewer
sees it beside the photo and can correct it, and the approved ID or licence level ends on that date (a driving licence ends on the
date from the licence details when he gave one). A date of today or earlier answers `422 DOCUMENT_EXPIRED` with
`fields.expiredOn`.

| `type` | Accepted `kind` |
|---|---|
| `government_id` | `national_id_front` · `national_id_back` |
| `selfie` | `selfie` — one image, no liveness step |
| `driving_licence` | `licence_front` · `licence_back` |
| `organization` | `badge` |

Any other pair answers `422 DOCUMENT_KIND_NOT_ACCEPTED`. Each row of `GET /account/verifications`
also lists `requiredDocuments`, `uploadedDocuments` and `missingDocuments`.

| Response field | Meaning |
|---|---|
| `id` | The stored document. |
| `kind` | Echoed back. |
| `scanStatus` | The upload is scanned, stripped of metadata and re-encoded **before** it is stored. A rejection is a 422 with `DOCUMENT_REJECTED_BY_SCANNER`, not a status you poll. |
| `url` | A **short-lived signed URL** (about 2 minutes) so the person can see what they uploaded. Do not cache it; ask again. |
| `verification` | The whole centre payload again, so you can re-render progress without a second call. |

#### `POST /account/verifications/{type}/submit` — active, profile complete

Returns the centre payload. `VERIFICATION_NOT_SUBMITTABLE` if a required document is missing —
read `error.fields` for which.

#### `POST /account/verifications/organization` — active, profile complete

**Request:** `organizationId`, `email` (must be on that organisation's domain).

`ORGANIZATION_EMAIL_MISMATCH` if the domain does not match.

---

## 4.4 Driver application and vehicles

> Becoming a driver: the application, the licence, the vehicle and its documents.
>
> **Screens** 31 · **Shapes** —

🔴 **Since 2026-11-01 (F2-1): the items go in any order.** None of these needs an approved ID
any more — start the application, add the licence and the car, upload the ID and the selfie, in
whatever order the driver likes, all as drafts. Two checks stay, at the end:

- **Submit** needs everything **uploaded and sent**: the ID and the selfie submitted (`under_review`
  or `approved`), the licence details and both licence sides, a car with its registration and its four photos.
  **Submit also sends the licence to review**, so don't call
  `POST /account/verifications/driving_licence/submit` yourself. Approving the driver approves the licence too.
- **Approval** (staff) needs the ID **and the selfie approved** (F2-2). The checklist shows which.

Publishing a commute (4.5) still needs `verified:government_id`.

#### `GET /driver/verification` — active, profile complete

**The four-item checklist your driver card is drawn from.** Reachable **without** any verification,
on purpose: it is the screen that explains what is missing.

**Four items in any order (D-07).** `groups[]` is the D1.4 list: `id_selfie` (parts `government_id`, `selfie`),
`driving_licence`, `car_licence` (part `vehicle_registration`) and `car_photos` (parts `front` · `back` · `inside` ·
`plate`, uploaded with `POST /driver/vehicles/{vehicle}/documents` as `type` `car_photo_front` · `car_photo_back` ·
`car_photo_inside` · `car_photo_plate`). Each `{key, state, detail, parts[] {key, state}, editable, editableUntil, rejection}`;
`detail` (localized, or `null` when nothing is known) is the line under the item (VAllDone): `driving_licence` "until
Mar 2029" (lower case: it is shown mid-line, "Driving licence · until Mar 2029") from the licence end date: the
reviewed date, else the typed one, else the `expiresAt` sent with the licence photo; `car_licence` and `car_photos` the car's plate, else its make and model;
`id_selfie` always `null`.
`state` is `missing` · `added` · `checking` · `approved` · `action_needed` · `expired`. `editable` stays `true` until
he submits (`editableUntil` is `null`: there is no deadline). The application **sends itself** when the last required
item is added ("That's everything"); `expectedHours` (24) is how long the check takes. **All four car photos are
required**: `car_photos` reads `missing` until the fourth slot is filled, and its parts and `editable` follow the same
rules as the other items (`added` while a draft, `checking` once submitted, `approved` with the car, `action_needed`
when the car details are refused or he is suspended). `completed` of `of` counts these four items.

**Why an item was refused (D-09).** `rejection` (on each group, and on each of `items[]`) is `null` unless that item
needs action: `{reason, reasonCode (blurry · glare · expired · name_mismatch · not_a_licence · other), side (front ·
back · null for both), canRetake, talkToUs}`. `talkToUs` is `true` for `name_mismatch`: open the support chat
(`POST /support/chat/messages` with `context` naming the item, A-10, 4.20) instead of the camera.

```
{ overall: "action_required", completed: 1, of: 4, licenceExpiresAt: null,
  actionItem: { key: "driving_licence", status: "action_needed", rejectionReason: "The licence photo is too blurry to read." },
  suspensionReason: null,
  items: [ { key: "government_id",       status: "approved",     rejectionReason: null, expiresAt: "..." },
           { key: "selfie",              status: "not_started",  ... },
           { key: "driving_licence",     status: "action_needed", rejectionReason: "The licence photo is too blurry to read.", ... },
           { key: "vehicle_registration", status: "under_review", ... },
           { key: "vehicle_details",     status: "not_started",  ... } ] }
```

**`items[]`, the five checks behind the four groups, in this order:** `government_id` · `selfie` ·
`driving_licence` · `vehicle_registration` · `vehicle_details`.

| `status` | Means |
|---|---|
| `not_started` | Nothing submitted. |
| `in_progress` | Something uploaded, not submitted for review. **The two car items and the licence stay here until the application is submitted**, even when everything is uploaded, and go back here if it is rejected or withdrawn. |
| `under_review` | With a reviewer. |
| `approved` | Checked and accepted. |
| `action_needed` | Rejected — **`rejectionReason` says which document and why.** A reviewer can reject the car's registration or its details on their own, and only that item reads this way. The reason is the reviewer's own words: show it as its own sentence, not inside yours. |
| `expired` | Was approved; the date has passed. |
| `suspended` | Car items only, while the driver is suspended. Nothing to replace: the reason is `suspensionReason`. |

🔴 **`rejectionReason` is per item, so you can say "replace only that document".** Rejecting one
item never clears the others — a test holds that. Do not send somebody back to re-upload all five.

🚗 **A rejected car paper.** The reviewer picks `vehicle_registration` or `vehicle_details` and writes
one reason. That item reads `action_needed` with the reason, `actionItem.key` names it, and the
application goes to `REJECTED` so it can be edited; the other car item reads `in_progress`. To fix it:

- `vehicle_registration`: `POST /driver/vehicles/{vehicle}/documents` with any registration type.
- `vehicle_details`: `PATCH /driver/vehicles/{vehicle}` with a change. A save that changes nothing does
  not count.

The reason clears on that call: the item stops being `action_needed`, `actionItem` goes `null`, and the
application reads `DRAFT`. Then the driver submits again. Until the item is fixed, submit answers
`422 DRIVER_APPLICATION_INCOMPLETE` with that item's key in `missing`.

| `overall` | Headline to show |
|---|---|
| `not_started` | "Complete driver verification" |
| `in_progress` | "Finish the remaining steps in any order, then submit for review". **Includes a complete draft nobody is reviewing yet:** when `GET /driver/application` answers `missing: []`, send the driver to submit. The driver always taps it; the app does not submit by itself. |
| `under_review` | "Driver verification in review". **Only once the application has been submitted.** |
| `action_required` | One item needs replacing, or the application was rejected. `actionItem` says which. |
| `verified` | Approved. |
| `expiring` | "Licence expires soon" — ⚠️ **still verified.** Show the warning, keep the verified badge, and use `licenceExpiresAt` for the date. |
| `renewal_required` | A document expired: **`actionItem.key` says which**, `driving_licence` or `vehicle_registration`. Publishing and driving are paused. For a licence, every active commute is also stopped (`operation: STOPPED`, `operationReason: licence_expired`) and upcoming seats are cancelled. `status` on the application is `EXPIRED_DOCUMENTS`, which reopens the licence for editing: resend it, submit, and Resume answers `422 DRIVER_LICENCE_EXPIRED` until a reviewer approves. |
| `suspended` | Driver access suspended — **passenger mode still works** (see 4.1 on `nextStep`). Every active commute is stopped (`operation: STOPPED`, `operationReason: driver_suspended`) and every upcoming seat is cancelled, inside the 12-hour lock too, with no fee. |

**`suspended` outranks everything**, including an expired licence: it is the state a person decided,
and the one that explains why her commutes stopped.

| Field | Meaning |
|---|---|
| `licenceExpiresAt` / the licence item's `expiresAt` | The date on the approved licence. If the reviewer gave none, the date the driver typed. `null` until the licence is approved. |
| `actionItem` | `{key, status, rejectionReason, side}` for the first item that needs the driver, so you do not have to read all five: `status` is `action_needed` or `expired`. `key` is an item key, car items included, or **`application`** only when the reviewer rejected the application as a whole. `null` when nothing is waiting, and for a suspended driver. `side` is the photo side the reviewer named (`front` · `back`), or `null`. |
| `suspensionReason` | One sentence for a suspended driver, written by staff. `null` otherwise. |

`completed` reads 4 for an approved driver with all four photos, and 3 when one document has expired.

`seatsOnLicence` (what he typed from the car licence, as the reviewer confirmed or corrected it; `null` until he types it) and `seatsOffered` (what his going trip offers,
`null` before he has one) draw "You offer 3 · you can raise it to 4 once approved" (D-08).

#### `GET /driver/eligibility` — active, profile complete

**Deliberately outside the verification gate**: its whole job is to tell somebody what they are
missing, so gating it would leave them with a refusal and no explanation.

| Field | Meaning |
|---|---|
| `eligible` | Whether they can start an application at all. |
| `blockers[]` | Objects, not plain codes: `{reason, nextStep, message}`. Empty when `eligible` is true. |
| `blockers[].reason` | Lower-case code: `account_not_active` · `phone_not_verified` · `profile_incomplete` · `date_of_birth_missing` · `below_minimum_age` · `already_a_driver` · `application_under_review` · `driver_suspended` · `not_eligible`. |
| `blockers[].nextStep` | The button to offer: `CONTACT_SUPPORT` · `VERIFY_PHONE` · `COMPLETE_PROFILE` · `OPEN_DRIVER_DASHBOARD` · `WAIT_FOR_REVIEW` · `NONE`. |
| `blockers[].message` | One sentence in the caller's language, ready to show. |

#### `GET` / `POST` / `DELETE /driver/application` — active, profile complete

`POST` creates or updates the draft; `DELETE` withdraws it.

| Field | Meaning |
|---|---|
| `status` | `DRAFT` · `PENDING_REVIEW` · `APPROVED` · `REJECTED` · `SUSPENDED` · `EXPIRED_DOCUMENTS`. |
| `licenceExpiry` | Date only. **Re-checked at the moment a run starts**, not only at approval — an expired licence stops that morning's trip. |
| `hasNationalId` / `hasLicenceNumber` | 🔒 **Booleans, not the values.** Both are stored encrypted and neither is ever returned. Your screen shows "on file", not the number. |
| `verifiedAt` | When a reviewer approved it. |
| `rejectionReason` | The reviewer's words. Show verbatim. |
| `missing[]` | What still has to be supplied before `/submit` will accept it. Drive your checklist from this rather than your own logic. |
| `vehicles[]` | The vehicle shape below. |

#### `PUT /driver/application/licence` — active, profile complete

**Request:** `nationalId` (14 digits), `licenceNumber`, `licenceExpiry` (must be in the future). **Every field is
optional** (owner, 2026-11-29): send what he typed, nothing for what he left empty; the reviewer fills the rest in
from the photo. A field you leave out keeps its value. The licence end date also arrives as `expiresAt` on the
licence photo (`POST /account/verifications/driving_licence/documents`), which sets `licenceExpiry` the same way.

#### `POST /driver/application/submit` — active, profile complete

🔴 **The app no longer needs to call this (D-0047).** The application goes to review by itself when the last missing item, car photos included, arrives: on `POST /account/verifications/{type}/documents`, `POST /account/verifications/{type}/submit`, `POST /driver/application`, `PUT /driver/application/licence`, `POST /driver/vehicles`, `PATCH /driver/vehicles/{vehicle}` and `POST /driver/vehicles/{vehicle}/documents`. An ID or selfie that was uploaded but not sent goes to review with it. Read the result from `GET /driver/verification` (`overall: under_review`). The endpoint still works, is idempotent, and is the way to get the reason when a complete application stays a draft (for example an expired licence).

`422 DRIVER_APPLICATION_INCOMPLETE` lists what is missing in `error.fields.missing`: any of
`government_id` · `selfie` (not yet submitted) · `licence_front` · `licence_back` · `vehicle` · `vehicle_registration` (no registration at all) ·
`registration_front` / `registration_back` (one side sent, this one missing) ·
`car_photo_front` / `car_photo_back` / `car_photo_inside` / `car_photo_plate` · `vehicle_registration` /
`vehicle_details` (a reviewer rejected it and it has not been replaced). **Never** `insurance` or
`inspection` (F2-15). The typed details (national ID, licence number, licence end date, the car's make, model,
year, colour, plate and seats) are **never** missing: they are optional, and the reviewer fills any left empty
(owner, 2026-11-29). A licence end date he did give that has passed, or is too close, still keeps it a draft.

#### `GET` / `POST /driver/vehicles` · `PATCH /driver/vehicles/{vehicle}` — active, profile complete

**POST/PATCH request:** `make`, `model`, `year`, `colour`, `plateNumber`, `seats`,
`transmission`, `fuelType`, `hasAc`.

**Every field is optional on POST** (owner, 2026-11-29): `POST /driver/vehicles` with `{}` creates his draft car,
so the car licence and photos can be uploaded to it before anything is typed. What he types with the car licence
(`make`, `model`, `colour`, `seats`, `plate`) and with the plate photo (`plate`) fills the draft car, and the reviewer
completes or corrects every field at the review. `seats` stays `null` until he types it or the reviewer sets
`approvedSeats`. `make` and `model` are two fields — split "Kia Sportage" before sending. `transmission`,
`fuelType` and `hasAc` are optional. Seat belts are **not** a field: the reviewer checks them and
sets `approvedSeats` (PROF-25).

**An approved driver can edit a replacement car** (2026-11-14): `PATCH` and document uploads are
accepted on a car of hers that is not active and is `PENDING` or `REJECTED`. Her active car and any
approved car stay locked (`409 VEHICLE_LOCKED`).

| Field | Meaning |
|---|---|
| `transmission` | `manual` · `automatic` · `null` (F2-5). Optional; anything else is a `422`. Older free-text values were mapped where unambiguous and cleared otherwise. |
| `plateNumber` | As entered. The normalised form we deduplicate on is internal and not returned. |
| `seats` | What the driver entered: total including the driver. It does **not** limit a commute — `approvedSeats` does. |
| `approvedSeats` | Set by RAFEEQ at the car review (F2-6, PROF-28): seats with working belts, at least 3. No commute or day may offer more, and the seat price is divided by it. `null` until reviewed — such a car cannot publish (`VEHICLE_SEATS_NOT_APPROVED`). |
| `tier` | `standard` · `comfort`, set at the review (PROF-26). Comfort is priced at a higher km rate and shown as a badge. |
| `hasAc` | In the **response**: air conditioning as confirmed by the reviewer (COM-44) — the value everything else reads. In the **request**: what the driver declares, stored as `declaredAc`. |
| `declaredAc` | What the driver declared (`true` · `false` · `null` if never said). The reviewer sees it and decides `hasAc`. |
| `submittedAt` | When the car was added — for "Submitted today". |
| `approvalValidUntil` | The date the car's approval ends: the earliest registration expiry the reviewer set, or `null` if none is set yet. After it the car becomes `SUSPENDED` with `suspensionReason: registration_expired`. |
| `rejectionReason` | Why the reviewer rejected this car, or `null`. Use it in the draft banner for `vehicle_rejected`. |
| `isActive` | Only one vehicle per driver may be active at a time. |
| `status` | `PENDING` · `APPROVED` · `REJECTED` · `SUSPENDED`. A commute can only be published on an approved, active vehicle. A deactivated car keeps `APPROVED` and can be activated again with no new review. |
| `suspensionReason` · `registrationRenewalSubmittedAt` | Why a `SUSPENDED` car is suspended, as a code, and when she last sent a renewal. The codes are `registration_expired` (its registration date passed) and `report` (staff suspended it after reviewing a report, PROF-35). Show a fixed sentence per code. 🔒 The text staff type is never sent: it is written for the audit log and can name the report it came from. |
| `documents[]` | `id`, `type`, `status`, `expiresAt`. **No path and no URL** — a document's storage path never appears in any payload. |

#### `POST /driver/vehicles/{vehicle}/activate` — active, profile complete

🔴 **This is how a driver replaces her car**, and three rules changed here.

| | |
|---|---|
| **The replacement must be approved first** | `422 VEHICLE_NOT_ALLOWED` otherwise. Add the vehicle, upload its documents, wait for a reviewer — then activate. An unapproved car cannot enter service. |
| **An approved driver can now add a vehicle** | She could not before: adding one answered `409 DRIVER_APPLICATION_LOCKED` once she was approved, so changing her car was impossible. The replacement starts `pending` and is reviewed on its own, while her current car keeps working. |
| **Her commutes and her riders move with her (BC-7)** | Every booking is kept. Her commutes move to the new car and each booked rider gets one `vehicle_changing` (make, model, colour; the plate shows on the ride day). When the new car holds fewer seats than riders are booked on a coming day, `activate` answers **`409 CAR_CHANGE_DROPS_RIDERS`** (`error.fields.commuteId`, `date`, `over`) and changes nothing; lower that day's seats first. The seat plan that moves riders to other weekdays is D-36 (step 5). |

**It can still be refused for seats.** If any of her commutes that isn't archived advertises more
seats than the replacement has, the whole swap answers `422` and nothing moves. **A paused commute
counts too:** it moves to the new car with the others and resumes on it, selling the seats it
advertises. The seat count is published and people search on it, so a commute selling four seats
cannot run in a three-seater. Re-size the commute first, or use a bigger car.

**The old vehicle is kept**, inactive, with its documents. It is what carried every completed
journey and the evidence that it was allowed to.

Makes this the active vehicle and deactivates the others, in one transaction — so there is never a
moment with none active, and never one with two.

#### `GET /driver/vehicles/{vehicle}` — active, profile complete

One car (D-35): the vehicle (as in the list) plus `papers[] {key: car_licence|driving_licence|national_id,
endsAt, state: valid|ends_soon|expired|checking, checkedAt, renewalEndsAt}`. `ends_soon` is within
`driver.paper_warning_days` (30). `checking` means a renewal he sent is waiting for a person: `endsAt` stays the
approved date (he drives until then) and `renewalEndsAt` is the date he typed on the renewal (`null` otherwise, or
when he typed none). A paper being checked is never listed as ending soon. A driving licence renewal can only be sent
once the old one has lapsed, so `checking` on `driving_licence` comes after `expired`.
`404` for somebody else's car. `driver_item_expiring` now comes twice per paper, at 30 and at 7 days before it
ends (`data.daysLeft`); an approved renewal sends `paper_renewed` with the new date. He keeps driving until the
old end date.

#### His papers: he types them, a person checks them (D-08)

Nothing reads the photos. He types the details and sends them with the upload, and **every paper goes to a
reviewer**, renewals included. The reviewer sees what he typed beside the photos and can correct any of it.

A paper that has ended: `422 DOCUMENT_EXPIRED` with `fields.expiredOn` ("This licence ended on 2 Mar 2025 · Retake with
the renewed licence").

`seatsOnLicence` is what he typed for the car licence, as the reviewer confirmed or corrected it; `seatsOffered` is
what his going trip offers, `null` before he has one: "You offer 3 · you can raise it to 4 once approved". Both are on
`GET /driver/verification`. Once approved he raises it with `PATCH /driver/commutes/{commute}/seats`, up to the car's
`approvedSeats` (`422 COMMUTE_SEATS_EXCEED_APPROVED` above it), which the reviewer sets with the licence's seats in
front of him.

**The plate riders see.** When a car is approved (with the application, as a replacement car, or at a renewal), the
plate for its car licence replaces the one entered with the car: the reviewer's correction if there is one, else the
`plate` he sent with the licence. With neither, the car's plate stays. A car paper with no end date takes the one he
typed. A renewal ends on the date the reviewer approves.

**A renewal (D-35)** waits for the reviewer. He keeps driving until the old end date, and `paper_renewed` carries the
new date once it is approved. If it is refused, upload it again with the details.

#### `GET /driver/vehicles/{vehicle}/seat-plan` · `POST /driver/vehicles/{vehicle}/activate` (D-36)

Change car without cancelling anyone. `seat-plan` → `{vehicleId, seats, days[] {commuteId, weekday, over, dates[],
riders[] {membershipId, bookingId, firstName, canMoveTo[]}}, blocked[] {commuteId, weekday, riders}}`: each
weekday of a trip moving to this car that has more booked riders than the car's seats, who rides it, and the
weekdays each weekly rider could move to. `blocked` lists the days where too few riders can move.
`activate` takes `{moves[] {membershipId, toWeekday}, keepOldCar[] {commuteId, weekday, untilDate}}`: a move
puts that rider's weekly seat on the other weekday and tells her (`seat_moved`); `keepOldCar` lets the current
car keep that weekday until `untilDate` while the new car runs the rest. **Activation keeps every booking**:
a plan that would still leave a rider without her seat answers `409 CAR_CHANGE_DROPS_RIDERS` with
`fields.commuteId`, `fields.date`, `fields.over`. Riders get `vehicle_changing`; each booking's `vehicle` is the
car that drives that day.

#### `POST /bookings/{booking}/seat-move/decline` — active, profile complete

She keeps her day (P-32, D-36): the moved seats go and her original weekday comes back; when the new car has
no room that day, the old car keeps it. Answers `{declined: true, weekday}`. `404` unless the booking came from a
move made to her. Her booking shows the move as `seatMove` (4.7).

#### `POST /driver/vehicles/{vehicle}/documents` — active, profile complete

**Request:** `type`, `file`, and optionally what he typed from the paper (D-08): `expiresAt` (`YYYY-MM-DD`, its end
date), and for the car licence (`registration`, `registration_front`, `registration_back`) `make`, `model`, `colour`,
`seats` (1–60, as printed on the licence) and `plate` (up to 20 characters; Arabic digits are stored as Latin). Send
each value with either side; where both sides carry one, the front's wins. On a car that is not approved yet they
also fill the car itself (seats only within 2–8). `car_photo_plate` takes an optional `plate` too, which sets the
car's plate (VCarPlateCheck). A plate another car already has answers `409 DRIVER_DUPLICATE_DETECTED`. The car
fields are ignored on other types.
An `expiresAt` of today or earlier answers `422 DOCUMENT_EXPIRED` with `fields.expiredOn`. On a renewal the old end
date stays until the reviewer approves the new one.

**Upload limits, on this endpoint and `POST /account/verifications/{type}/documents`:** a file up to
**8 MB** and **16 megapixels**. Over 8 MB answers `422 VALIDATION_FAILED`; a whole request over
**12 MB** answers `413 PAYLOAD_TOO_LARGE`, in the standard error envelope.

| `type` | |
|---|---|
| `registration_front` · `registration_back` | **The car licence, both sides (F2-4).** The only car paper required. |
| `registration` | One image of it — what the app sent before F2-4. Still accepted and still enough on its own. |
| `insurance` · `inspection` | Accepted, **never required**: they block nothing — not submit, approval or activate (F2-15). |
| `car_photo_front` · `car_photo_back` · `car_photo_inside` · `car_photo_plate` | The four car photo slots (D-07). **All four are required to submit.** A new photo clears a car-details refusal. |

---

## 4.5 Commutes (driver)

> A driver publishing a commute — the route, the weekly schedule, the price, and pausing or archiving it.
>
> **Screens** 24 · 25 · **Shapes** the commute offer, at the end of this chapter

#### `GET /commutes/options` — active, profile complete

What the Create Commute form needs before its first call. An unverified driver can read it.

| Field | Means |
|---|---|
| `maxPickupStops` · `maxDropoffStops` | The most suggested points of each kind (COM-31: 3 and 3). The admin can move them, so stop the Add button at these numbers. |
| `maxDetourMinutes` · `matchRadiusMeters` | RAFEEQ's limits for every commute. |
| `maxScheduleMonths` | The longest window the schedule accepts. |
| `preferences[]` | The keys to offer on the Preferences step (COM-39). |
| `canMarkWomenOnly` | Whether to show the Women-only switch (COM-39). |
| `defaults` | What the server uses for a value you leave out: `commuteType`, `direction`, `audience`, `allowsCustomPickup`, `startDate`, `endDate`. |

#### `GET /commutes` · `GET /commutes/{commute}` — active, profile complete

The caller's own commutes, drafts included. Full shape in 4.5. `?status=` filters, comma-separated in
any case: `?status=draft` is how a saved draft comes back. A driver can hold several drafts. A
discarded draft is not listed. A driver with no commutes gets an empty list. Each commute carries `missing[]` (what still stands between it and publishing) and, on a draft, `stepsDone` of `stepsTotal` (3: route, days and time, car and seats; `null` once published) for "Setup · 2 of 3" (D-06). **Start over** is `DELETE /commutes/{commute}` on the draft, which answers `meta.undo` ("Old draft cleared · Undo"); the server fills the new draft from his saved Home and Work (see `POST /commutes`), so the app sends no route for it. 🔴 **Not the passenger's
detail call** — a passenger reads a commute with `GET /commutes/{commute}/public` (4.6).

#### `POST /commutes` — active, profile complete

Creates a **draft**, and every field is optional. An unverified driver can create one (PROF-19): the
gate is at publish.

**The route starts from his saved places (D-06).** The new draft's `locations[]` already hold his Home as the origin
and his Work as the destination (`GET /me/places`); `direction: return` turns them around. With only one of the two
saved, only that end is filled; with neither, or with both on the same spot (within 200 m), the draft has no route.
This covers **Start over**: delete the draft, create a new one, and send no route unless he changes it.
`PUT /commutes/{commute}/route` replaces it as a whole, as before.

**One setup, both directions (D-05).** `POST /commutes` and `PATCH /commutes/{commute}` (on a draft) also take

```json
{ "daysMask": 42,
  "going": { "arriveByLocal": "08:00", "perDay": { "thu": "09:00" } },
  "return": { "enabled": true, "leaveAtLocal": "17:10", "perDay": {} },
  "seats": 3, "rules": { "whoCanRide": "everyone", "noSmoking": true } }
```

In **one transaction** they save the Going schedule and create (or update) its linked Return with the
reversed route, the same days and seats, and its leave times. `return.enabled: false` drops a draft
Return. The Return needs the Going's road: without a route (none saved above and no `PUT /commutes/{commute}/route` yet) a `return` answers
`422 COMMUTE_INCOMPLETE` with `missing: [route]`, and nothing is saved. `perDay` keys are `sat` … `fri`.
The commute then carries **`seatsMax`** (the car's approved seats, `null` until reviewed; every commute response
loads the car, so it is never `null` only because it was left out),
**`firstTrips`** (the first three dates still ahead, today included) and **`firstTripSkipped`** (always `null` since
2026-12-02: there is no notice before the first drive, so a trip published at 08:00 leaving at 08:30 drives today):
"First trips · Tue 20 Oct · Thu 22 Oct · Sun 25 Oct".

| Field | Left out |
|---|---|
| `commuteType` (`recurring`/`one_time`) | `recurring`. The beta form sends nothing. |
| `vehicleId` | The active car, or none. With no car the draft has `vehicleId: null` and `vehicle` in `missing[]`. A draft can hold any of the driver's cars; publishing needs it approved and active. Someone else's car answers `404`. |
| `direction` (`going`/`return`) | `going`. New builds always send it. `to_work` / `to_home` from old builds are read as `going` / `return`; the answer is always `going` / `return`. A Going commute is timed by its promised arrival, a Return by its promised leave time (see **Return trips** below). It can change on a draft (`PATCH`), never after publishing (`409 COMMUTE_NOT_EDITABLE`). |
| `seatsTotal` (1–7) | The car's `approvedSeats`, or `null` until the car has them. Never more than `approvedSeats` (`422 COMMUTE_SEATS_EXCEED_APPROVED` with `error.fields.approvedSeats`). |
| `audience` (`women_only`/`any_verified`) | `any_verified`. |
| `minTrustLevel` (0–4) | `0`. |
| `allowsCustomPickup` | `true`. It only decides whether a passenger may ask to move a **confirmed** pickup (`POST .../pickup-request`, `pickup-preview`). A seat request's own points never depend on it (BOOK-08). |

An account without the `DRIVER` capability, or a suspended driver, gets `403 DRIVER_NOT_ELIGIBLE`.

🔴 **No price field any more** (P-1, D-0016). RAFEEQ computes the seat price from the route length,
the car's tier and its approved seats — see `GET /commutes/{commute}/price`. A
`pricePerSeatPiastres` sent here, in `PATCH /commutes/{commute}` or in `perDay` is **refused** with
`422 VALIDATION_FAILED` on that field — drop it from the form.

🔴 **No detour or walking limit from the driver any more** (C-1, COM-31). `maxDetourMinutes` and
`maxWalkMinutes` are RAFEEQ's admin settings for every commute; sending either is refused with
`422 VALIDATION_FAILED`. Remove both controls from the form.

#### `PATCH /commutes/{commute}` — active, profile complete

Works on a draft, which is how the Preferences step saves, and after publishing. Takes `vehicleId`,
`seatsTotal`, `audience`, `minTrustLevel`, `allowsCustomPickup` and `rules`. On a published or paused
commute it needs a verified identity (`403 VERIFICATION_REQUIRED`) and **applies to days generated
from now on, never to a day somebody already booked.** Route and schedule lock once published
(`COMMUTE_NOT_EDITABLE`, 409).

`rules` is `{whoCanRide, noSmoking, acOn, quiet, smallBags}`, sent and answered with the same keys. Each key you
send changes only that rule; keys you leave out keep their value:

| Key | Type | Chip |
|---|---|---|
| `whoCanRide` | `everyone` · `women_only` | Who can ride |
| `noSmoking` | bool | No smoking |
| `acOn` | bool | AC on |
| `quiet` | bool | Quiet ride |
| `smallBags` | bool | Small bags only |

Any other key answers `422 VALIDATION_FAILED`.

#### `PUT /commutes/{commute}/route` — active, profile complete

**Request:** `origin{lat,lng,address,placeId}`, `destination{...}`, `pickups[]`, `dropoffs[]`. A PUT
because the route is replaced whole. The limits are `maxPickupStops` and `maxDropoffStops` on
`GET /commutes/options` (3 and 3 today). A point used for both goes in both lists, and counts once
towards each limit.

A suspended driver's draft is read-only: `PUT /commutes/{commute}/route`, `PUT /commutes/{commute}/schedule` and `PATCH /commutes/{commute}` answer `403 DRIVER_NOT_ELIGIBLE`, and `DELETE /commutes/{commute}` still works. `PUT /commutes/{commute}/route` recalculates the estimated departure on days worked out from the arrival. A stop too far from the road answers `pickups.{index}` or `dropoffs.{index}`, by its position in your list, for every such stop. A stop is too far when it is more than **3 km** from the road between origin and destination (`commute.far_radius_meters`, the same limit as an edit), or more than the platform's detour minutes out of the way.

`422 COMMUTE_ROUTE_INVALID`: `error.fields.route` when the ends are the same place or there are too
many stops, `error.fields["pickups.0"]` when that stop is too far off the road.

#### `PATCH /driver/commutes/{commute}/seats` — active, profile complete

Seats on a published or paused commute. **Request:** `seatsTotal`, `scope` (`only_this_occurrence` ·
`all_future_on_this_weekday` · `all_future_days`), and `scheduledTripId` except for `all_future_days`.
Reaches days already generated. Answers `{seatsTotal, scope, updatedDays, tripIds[]}`.
`409 COMMUTE_SEATS_CONFLICT` below the seats taken, `422 COMMUTE_SEATS_EXCEED_APPROVED` above the car's
approved seats, `409 COMMUTE_NOT_EDITABLE` on a draft or archived commute.

#### `GET /commutes/{commute}/route-preview` — active, profile complete

The road for the Route step (COM-02). Call it after saving the route.

```json
{ "polyline": "ezq{Dg~d~D…", "distanceMeters": 46206, "durationSeconds": 5940 }
```

`polyline` is the road from Start to End (the suggested points are not stops) as a Google encoded polyline, measured
with the settings in "Drawing the road" below; draw it and skip your own Routes call. It is `null` when the server has
no road younger than 30 days (or Google did not answer): then ask Google yourself, as before. The distance and time are
the same road's, which is what the price uses.

`503 COMMUTE_ROUTE_UNAVAILABLE` means the road can't be calculated right now: show "Route not
available" with Retry and keep Next disabled. A failed answer isn't cached, so Retry asks again.
`COMMUTE_ROUTE_INVALID` is different: the driver has to change a point. `422 COMMUTE_INCOMPLETE` with
`error.fields.missing: ["route"]` means no route is saved yet.

#### `PUT /commutes/{commute}/schedule` — active, profile complete

**Request:** `daysMask`, `promisedArrivalTime` **or** `departureTime` (`HH:MM` or `HH:MM:SS`, **local wall
clock**; `HH:MM` is read as `HH:MM:00`, here and in `perDay`), `timezone`, `startDate`, `endDate`, `perDay`.

`startDate` defaults to tomorrow and `endDate` to 12 months later (`defaults` on
`GET /commutes/options`). Saving again without dates keeps the dates already saved. **Never show the
end date.** Each night, a recurring commute ending within 7 days with a trip in the last 30 days gets
12 more months, and nobody is told. Otherwise it is archived the night after `endDate`, and the driver
gets `commute_archived` (button: Duplicate) and its waiting list gets `waitlisted_commute_ended`
(button: Find another commute).

`daysMask` is required on a recurring commute (`422 COMMUTE_INCOMPLETE` on `daysMask`). A one-time
commute takes `startDate` alone.

🔴 **No earliest departure (COM-41).** The driver sets the arrival and the seats. The departure is worked out, and moves earlier by at most the whole-trip limit of the tier in use.

🔴 **New (C-2, COM-15): send the arrival, not the departure.** Leave `departureTime` out and send
`promisedArrivalTime`: RAFEEQ works out when the driver leaves from the route and that morning's
traffic, for every day. Each time a rider is confirmed or leaves a day, the departure for that day is
timed again and, if it moved, the driver gets a `departure_time_changed` notification
(`data.scheduledTripId`, `data.commuteId`; the body says the new time). **Sixteen hours before a day
it freezes.** Read each day's time from `departureLocal` on the trip, never from the form. A day sent
with a `departureTime` keeps it exactly and is never moved — that is the old behaviour, still
accepted. Neither field → `422` on `departureTime`.

**New: each weekday can differ.** Two optional fields, and **sending neither behaves exactly as
before** — one time, one price, one seat count for the whole week.

| Field | Means |
|---|---|
| `promisedArrivalTime` | `HH:MM` or `HH:MM:SS` local. When you promise to arrive, applied to every day unless a day overrides it. ⚠️ **Arriving later than this counts against the driver's on-time rate**, outside a five-minute tolerance. Omit it and no promise is recorded — and nothing is scored. |
| `perDay` | Per-day differences, **keyed by the day's bit**: `{"2": {"departureTime": "06:30:00", "seatsTotal": 2}}` sets Sunday only. It can stand alone when every day has its own time. Each day accepts `departureTime`, `promisedArrivalTime`, `seatsTotal` (≤ `approvedSeats`). **No per-day price**: the price is RAFEEQ's, the same every day of the commute. |

```
PUT { daysMask: 62, departureTime: "07:05:00", startDate: "...", endDate: "...",
      promisedArrivalTime: "08:00:00",
      perDay: { "2": { departureTime: "06:30:00", seatsTotal: 2 } } }
```

The bits are the same ones `daysMask` uses: **1** Sat · **2** Sun · **4** Mon · **8** Tue ·
**16** Wed · **32** Thu · **64** Fri.

Anything you leave out of a day follows the top-level values, and a day you do not mention runs like
the rest of the week. **Use it when a day genuinely differs** — an early Sunday, a cheaper Thursday,
one fewer seat on the day she takes her own child.

> 🔴 **Each day's trips are generated from that day's own values**, and the trip snapshots them. So a
> Sunday priced at 2500 produces Sunday occurrences at 2500 while the rest of the week keeps the
> commute's price — and a later price change still only affects **future** trips.
>
> Sending the whole thing again **replaces** the week; it never merges. A day you drop disappears.

#### `GET /commutes/{commute}/price` — active, profile complete

The seat price RAFEEQ computed (P-1 → P-3, PAY-42). **Read-only** — the driver cannot change it.
Replaces the old `price-suggestion` slider.

| Field | Meaning |
|---|---|
| `seatPricePiastres` | What a passenger pays for one seat. |
| `driverSharePiastres` · `keepPiastres` | What the driver keeps of each seat ("Each seat EGP 85 · you keep EGP 68"). Both carry the same number. |
| `feePiastres` | The YuGo fee taken out of each seat (D-03): `seatPricePiastres − keepPiastres`. |
| `commission` | `{percent, minPiastres}` the price was computed with ("YuGo fee 20%"). |
| `distanceKm` | The road length the price was computed from, one decimal. |
| `tier` · `approvedSeats` | The car review the price depends on; `null` while the draft has no car. |

**The formula (D-03, 2026-11-28):** the **seat price** comes from the road (km rate × km ÷ seats, at least 3), rounded
**up** to the next whole pound. The fee is taken out of it: `fee = max(round(rate × seat), minimum)` (20%, EGP 8) and
`keep = seat − fee`. EGP 85 → fee 17, keep 68. The passenger pays the seat price and nothing on top. Each day keeps the price it was
generated with: a rate or rounding change reaches **only days generated after it** (up to 30 days ahead), so a
commute's existing days keep their old price until the horizon reaches new ones.

A draft with **no car yet** is priced from its own road with no car (D3When, "Seat EGP 85 · You keep EGP 68"):
the same fields, with `tier` and `approvedSeats` `null`. `COMMUTE_INCOMPLETE` (422) with `error.fields.missing`
(`route`) when the draft has no route yet. `VEHICLE_SEATS_NOT_APPROVED` (409) while its car has not been reviewed — nothing for the driver to
fix, he waits for the review. The form carries on without a price; publishing is what's refused.

#### `GET /commutes/{commute}/road-pickups` — active, profile complete

Pickups where riders wait (D-04, D1.2): `{road {polyline, km, minutes}, suggested[] {id, label, lat, lng, riders,
offRoadMinutes}, moreRiders, candidates[] {id, label, lat, lng, riders, addedMinutes, tooFar}, maxPickups,
pickupsLeft}`. Points come from riders watching a road within `commute.demand_corridor_meters` (1500 m) of his,
going toward his end, each **snapped to a public place** (a gate, mall, market or station) — never a rider's home;
riders are counted, never named. Most riders first, then fewest minutes. Only the 6 shown are timed; `suggested` are
on his road (≤ 1 min), `candidates` add minutes, `tooFar` past the whole-trip cap
(`commute.own_stops_max_added_minutes` 10, `commute.own_stops_max_added_meters` 5000). `moreRiders` counts riders at
points not shown. Adding one is `PUT /commutes/{commute}/route` with `pickups[]`. `422 COMMUTE_INCOMPLETE` without a
start and an end.

#### `GET /commutes/{commute}/road-demand` — active, profile complete

Road demand on his trip (D-11, D-10): `{extraDays[] {weekday, riders}, wayBack {riders, wantedLeaveLocal, yourLeaveLocal,
seatsFree} | null, times[] {arriveByLocal, riders}, demandCount}`. Built from the trips riders need whose start is within
5 km of his start and whose end is within 3 km of his end. `extraDays` are weekdays he doesn't drive that riders want;
`times` are the arrival times riders ask for, most riders first; `demandCount` is the riders whose days overlap his
("12 riders already want this road"). No names. `404` for somebody else's trip. "Add Monday" is a change (D-29).

#### Trips riders need (D-42 → D-45) — active, profile complete

`GET /driver/trips-riders-need?near=anywhere|lat,lng&cursor=` → `{total, items[]}`, `meta.nextCursor`. Riders who watch
the same road (start within ~1 km, same end, arrive within the same 30 minutes, overlapping days) are one item, rebuilt
every 10 minutes. Item: `{id (clusterKey), riders, originLabel, destinationLabel, daysMask, firstDriveDate,
going {arriveByLocal, riders}, wayBack {leaveAtLocal, riders} | null, free {fromLocal, toLocal, hours, nearLabel} | null,
keepPerDrivePiastres}`. Most riders first. `near` defaults to `anywhere`; with a point it keeps the trips starting near it.
Labels are area and place names, never what a rider typed; riders are counted, never named.

`GET /driver/trips-riders-need/{clusterKey}` adds `origin {lat, lng}`, `destination {lat, lng}`, `polyline` (an encoded
line through the start, the pickups and the end, for the map; not a driven road), `pickups[] {label, riders, lat, lng,
plannedLocal, addedMinutes}` in road order (each pickup's own time; `addedMinutes` is the drive from the stop before),
`day[] {kind (leave · arrive · free · leave_back · back), local, hours?}`, `firstDrives[] {date}` (today included when still ahead), `tooSoon` (always `null`)
(the day too soon to fill) and `keep {perDrivePiastres, perWeekPiastres, seats, seatPricePiastres}` (`seats` is the
riders a car of four would carry, `seatPricePiastres` one seat's price on this road). `404` once the riders are gone.

`POST /driver/trips-riders-need/{clusterKey}/draft` → `201 {commuteId, status, wayBack {enabled: false, riders,
leaveAtLocal}}`: a draft trip with that road, pickups, days and time, ready to check and publish. When it is published,
each rider watching it gets `trip_live_for_you` (the way back: `way_back_live_for_you`). A driver whose saved Home is in a
new trip's area gets `trip_riders_need_near_you` in the inbox.

#### The Manage sheet: a day, a pause, a delete (D-29) — verified

Each call takes either direction's id; the trip's **two directions** are handled together (the linked way back too).

**`GET /commutes/{commute}/upcoming-days`** → `{ days[] { date, hoursAway, legs[] { leg: going|return, tripId, departureAtLocal, riders } } }`:
the next 14 drive days, for "Tue 27 Oct in 34 h · Thu 29 · Sun 1 Nov". `riders` counts confirmed riders.

**`GET /commutes/{commute}/days/{date}/cancel-preview?legs=both|going|return`** (default `both`) →
`{ legs[] { leg, tripId, departureAtLocal, riders[] { firstName } }, feePiastres, notice: free|partial|late, feePercent, hoursAway }`.
The fee is by notice, per confirmed seat of each chosen leg: `fees.driver_cancel_free_hours` (16) or more → free;
down to `fees.driver_cancel_short_hours` (10) → `fees.driver_cancel_mid_percent` (10 %); under → `fees.driver_cancel_short_percent` (25 %).
`date` is `YYYY-MM-DD` (Cairo).

**`POST /commutes/{commute}/days/{date}/cancel { legs, reason? }`** cancels the chosen legs of that day in one call
and answers `{ date, legs[] { leg, tripId, ridersTold }, feePiastres, notice }` with **`meta.undo`** (1.13). Riders'
bookings become `CANCELLED_BY_DRIVER` (`cancelledReason: day_cancelled`); each rider gets `trip_day_cancelled`, and
the fee and the reliability event are written, **only once the undo window passes**. Undo restores the days,
bookings, seat offers and one-day requests exactly. `TRIP_NOT_CANCELLABLE` (409) when the date has no drive left
to cancel.

**Pause (D5.5, H15).** The driver picks the **first day off** (`from`). Riders keep their seats until then and
lose them from that day.

- **`GET /commutes/{commute}/pause-preview?from=YYYY-MM-DD`** → `{ from, dates[] { date, hoursAway }, riders[] { firstName, weekdays[] }, feePiastres, notice: free|partial|late, feePercent }`.
  `dates[]` are the choices; `riders[]` everyone booked from `from` on, on either direction.
- **`POST /commutes/{commute}/pause { from }`** (`from` today to 90 days ahead): new requests close **at once**
  (`intake: PAUSED_FOR_PAUSE`, so `POST …/seat-requests` answers `409 COMMUTE_NOT_TAKING_REQUESTS`), booked
  drives go on (`operation` stays `RUNNING`), riders booked from `from` get **`commute_pausing`**, and the fee is
  charged **now**: the driver-cancel tiers above, priced from the tap, on the confirmed seats of the **first drive
  day on or after `from`, both directions**. Later days are free; no riders on that day → free. A reliability
  event is recorded only when there is a fee. `from` today applies at once. A pause from a later day answers
  `meta.undo` (1.13): Undo reopens requests, tells nobody and refunds the fee. A pause from today answers
  `meta.undo: null`.
- **On `from`** the `commutes:apply-pauses` sweep sets `operation: PAUSED`; bookings from that day become
  `CANCELLED_BY_DRIVER` with `cancelledReason: commute_paused` — no second fee, nothing on the rider's record, and
  **no waiting list**. Weekly riders are remembered with their weekdays for the way back.
- **`POST /commutes/{commute}/resume`** — **before `from`**: cancels the pause, `intake: OPEN`, `pausedFrom: null`,
  the fee is credited back, the riders told get **`commute_pause_cancelled`**. **After it**: `operation: RUNNING`
  and `intake: OPEN` at once; each remembered rider is offered her old weekdays back first (seat offers with
  `source: driver_resume`, a head start, card reason `seat_back_offered`) and gets **`commute_resumed_seat_back`**
  with `data.fromDate`. A trip **stopped** by staff or a lapsed paper resumes as before.
- **`COMMUTE_NOT_PAUSABLE`** (409, `error.fields.status`, `intake`, `operation`): a draft, archived, already
  pausing, paused or stopped trip, or one whose fee is overdue.
- A drive running late (its scheduled time passed, the declared late time still ahead) is still to come: a pause
  from that day frees its seats and its fee is priced from the scheduled time.
- Owed rides (P-41) on a booking that a pause, delete, cancelled day or swap frees move to her next ride with that
  driver, or stay owed until `settleBy`.

**Delete (D5.6).**

- **`GET /commutes/{commute}/delete-preview`** → `{ riders[] { firstName, weekdays[] }, nextDriveAt, nextDriveAtLocal, hoursAway, feePiastres, notice: free|partial|late, feePercent }`.
  The **next drive** is the earliest drive of **either direction** with at least one confirmed rider (drives with
  nobody don't count); `null` with no riders. A drive whose time has passed but whose declared running-late
  time (`POST /trips/{trip}/running-late`) is still ahead counts, priced from its scheduled time, so it is always
  `late`. Fee, on that drive's seats only: free with no riders or when it is
  `fees.driver_delete_free_hours` (24) or more away; under that `fees.driver_delete_partial_percent` (10 %); under
  `fees.driver_delete_late_hours` (10) `fees.driver_delete_late_percent` (25 %).
- **`DELETE /commutes/{commute}`** archives **both directions** and answers the commute with **`meta.undo`**.
  Nothing is told, freed or charged until the window passes; then every rider's bookings become
  `CANCELLED_BY_DRIVER` (no fee and no record for her), each rider gets one **`commute_deleted_seat_cancelled`**
  (`data.fromDate`), requests and waiting-list places close as `COMMUTE_ARCHIVED`, and the fee and one
  reliability event are written when there is a fee. Undo restores the trip exactly. **`COMMUTE_LIVE`** (409,
  `error.fields.tripId`) while a drive of either direction is live.

#### `POST /commutes/{commute}/publish` — verified

Computes the route, writes the search box, generates the first bookable days, and **publishes the
linked Return too** when it is complete (D-05). Re-checks driver and vehicle.

**Before the driver is verified** (his application is a draft or waiting for review) it answers `200`
with `status: AWAITING_VERIFICATION` on both directions, and nothing is bookable yet. They go live **by
themselves** the moment he is verified (`driver_verified`), with no second tap. If the approved car has no AC, a trip that asked for AC goes live with AC off (the car decides), so it never stays waiting for that.

| Code | Status | `error.fields` | Means |
|---|---|---|---|
| `VERIFICATION_REQUIRED` | 403 | `verification[]` | Show "Finish driver verification to publish". |
| `COMMUTE_INCOMPLETE` | 422 | `missing[]` | Something isn't filled in. |
| `COMMUTE_SCHEDULE_OVERLAP` | 409 | `commuteId` (the **other** commute), `otherDirection`, `otherOriginLabel`, `otherDestinationLabel`, `weekdayBits[]` (the clashing days), `otherStartsAtLocal`, `otherArrivesAtLocal`, `earliestStartLocal` or `latestArrivalLocal` (one is set, `HH:MM`), `gapMinutes` | D3: another published or paused commute of his runs on a shared weekday on a date both run, and one starts before the other's arrival + `gapMinutes` (10). Checked on `PUT .../schedule` of a draft, publish, resume and change proposals. Show "Your Going commute arrives at 10:00. Your return can leave from 10:10." on the clashing days. |
| `COMMUTE_NOT_GOING` | 422 | `direction` | A `going`/`return` setup sent on a Return. |
| `COMMUTE_AC_NOT_AVAILABLE` | 422 | `rules.ac` | The reviewed car has no AC. Also on `PATCH`. Lock the chip with "Your car is registered without AC". |
| `WOMEN_ONLY_NOT_ALLOWED` | 422 | `rules.whoCanRide` | The driver's ID gender isn't female. On `POST`, `PATCH`, resume and `PUT /account/ride-rules`. |
| `COMMUTE_INVALID_TRANSITION` | 409 | `status[]` | It isn't a draft or can't be published from this status. |
| `COMMUTE_VEHICLE_UNAVAILABLE` | 422 | none | The car isn't approved and active. |
| `VEHICLE_SEATS_NOT_APPROVED` | 409 | `vehicleId[]` | The car has no approved seats yet. |
| `COMMUTE_SEATS_EXCEED_APPROVED` | 422 | `seatsTotal[]`, `approvedSeats[]` | A day offers more seats than the car has. |
| `DRIVER_NOT_ELIGIBLE` | 403 | `driver[]`: the profile status, such as `SUSPENDED` or `PENDING_REVIEW` | The driver isn't approved. A suspended driver gets its own `message`, safe to show. |
| `DRIVER_LICENCE_EXPIRED` | 422 | none | The licence lapsed. |
| `DRIVER_COMMISSION_OVERDUE` | 403 | `amountOwedPiastres[]`, `dueAt[]`, `weekStart[]` (the oldest unpaid week, `YYYY-MM-DD`) | Commission is unpaid past its Friday (PAY-12). **Existing rides continue.** The same refusal applies to `resume`. Show the amount and how to pay. |

`DRIVER_DEBT_LIMIT_REACHED` is gone (D-0006).

#### `PATCH /commutes/{commute}/auto-book` — verified

**Book riders who fit (D-17, P-12).** Body `{enabled}`; answers the commute with `autoBook: {enabled}`. With it on,
a request that **fits** books at once (the pickup is one of his stops and the drop-off his stop or destination,
on his days and times) when the rider is verified with a rating ≥ `booking.auto_book_min_rating_tenths` (45 = 4.5)
or has no rating yet (Q-3). `POST /commutes/{commute}/seat-requests` then answers `201` with the **approval
shape** (`seatRequest.status: APPROVED`, `bookedInstantly: true`, `bookings[]`), full days waitlisted as on
`/approve`; a fitting request on a full day goes straight to `WAITLISTED`. The driver gets **`rider_auto_booked`**
each time instead of `seat_requested`. Requests that don't fit still come to him. Answering this call (either
value) also dismisses the suggestion below.

#### `POST /commutes/{commute}/duplicate` — verified

The create shortcut on the commute menu. Answers **`201`** with a **new draft** and leaves the original
exactly as it was. The way back is no longer a shortcut: it is part of the one setup (D-05, below on
`POST /commutes`); the separate way-back call is gone (BC-12).

🔴 **It copies no passenger** — no booking, no seat request, no waiting list, no group, no generated day.

| | `duplicate` |
|---|---|
| Route | Identical. |
| Terms, preferences | Copied: seats, price, detour and walk limits, ride rules, trust level, custom-pickup. |
| Schedule | Copied, **window moved**: a schedule may not start in the past, so the start becomes **tomorrow** when the original's has gone by. If the original's window is entirely past, `schedule` comes back **`null`**. |
| Status | `DRAFT`. |

It also leaves `corridor`, `routePolyline`, `routeDistanceMeters` and `routeDurationSeconds` empty:
those are computed at publish, and copying them would describe a different journey.

Refusals are a creation's, because that is what this is: `422 COMMUTE_VEHICLE_UNAVAILABLE` if the car
has since been replaced or suspended, `422 DRIVER_NOT_ELIGIBLE` / `LICENCE_EXPIRED` for her own
standing, `404` for somebody else's commute. An **archived** commute can be duplicated — reviving
last term's pattern is one of the main reasons to reach for the button.

⚠️ v5 proposes these under `/driver/commutes/{id}`; every other commute-management endpoint here
lives under `/commutes`, so these do too.

#### Return trips (2026-11-23)

A commute is **Going** (`going`, ذهاب) or **Return** (`return`, عودة), never both.

**Timing.** A Going commute keeps today's rule: `PUT .../schedule` takes `promisedArrivalTime` (every
day, or per day in `perDay`) and the departure is worked out. A Return takes **`promisedDepartureTime`**
in the same places (`{"perDay": {"2": {"promisedDepartureTime": "17:00:00"}}}`), refuses
`promisedArrivalTime` (`422 VALIDATION_FAILED` on that field) and needs a leave time on every day
(`422 COMMUTE_INCOMPLETE`, `missing: ["promisedDepartureTime"]`). A Going commute refuses
`promisedDepartureTime` the same way. 🔴 A Return's departure **never moves**: no re-timing as riders
join, no `departure_time_changed`. Its arrival is estimated from the route and that evening's traffic
and moves later as riders join. `weekdays[]` rows carry `promisedDepartureTime` and
`estimatedArrivalTime`; `departureIsComputed` is `false` on a Return.

**Day fields.** Every day row (`upcomingTrips[]`, search results and `otherDays[]`, `/matches`, a
booking's `trip`, Home's `nextJourney`, `nextRun`, `laterThisWeek[]`, `expiredRun`, `GET /driver/trips`,
seat offers) adds:

| Field | Meaning |
|---|---|
| `direction` | `going` · `return`. |
| `promisedDepartureAt` / `promisedDepartureLocal` | A Return day's promised leave time (`Y-m-d H:i:s` like `departureLocal`). `null` on a Going day. |
| `estimatedArrivalAt` / `estimatedArrivalLocal` | Where the run is expected to arrive at the end of the route that day. On a Going day it is the promised arrival. |
| `promisedArrivalLocal` | Unchanged; `null` on a Return. |
| `departureLocal` | Unchanged: when the run leaves (on a Return, the promised leave time). |

On a Return day `BOOKING_BREAKS_FROZEN_PROMISE` never applies (there is no arrival promise): a seat is
judged on capacity and detour. On time means **leaving** within 5 minutes of the promised leave time.
Pickup times count forward from the leave time. Change proposals on a Return take
`promisedDepartureTime` instead of `promisedArrivalTime`; the proposal's `changes` and `previous`
both carry it (`"17:00:00"` → `"17:15:00"`), every proposal (driver's and passenger's) carries
`direction`, and an overlap answers the same `409 COMMUTE_SCHEDULE_OVERLAP` fields as the schedule.

**Home's drop-off on a Return.** `nextJourney.dropoff` adds `estimatedArrivalAt` /
`estimatedArrivalLocal`: when the run is expected at **her** drop-off (the end of the route when her
point can't be placed). `nextJourney.estimatedArrivalLocal` stays the end of the route. Once the run
starts, `nextJourney.live.arrivalEtaAt` is the live ETA to her drop-off.

**Overlap (D3).** Two of his commutes clash when they share a weekday on a date both run and one
starts before the other's arrival + 10 minutes (`commuteGapMinutes` in `GET /commutes/options`, an
admin setting). A Going day starts at its earliest possible departure (the worked-out one less the
30 minutes it can still move earlier); a Return day ends at its estimated arrival. Only published and
paused commutes count. Refused with `409 COMMUTE_SCHEDULE_OVERLAP`.

**Search and demands.** `GET /search/commutes` and `/browse` take `direction` (default `going`); only
that direction comes back. A Return search takes **`leaveAt`** (`HH:MM`): a Return fits when it leaves
in `[leaveAt, leaveAt + returnWindowMinutes]` (30, an admin setting, in `GET /commutes/options`);
`arriveBy` and the arrival window are ignored. Results carry `direction`, the day fields above and
`returnCommute` (a Going result's published Return). Recent searches keep `direction` and `leaveAt`.
`wantsReturnTrip` is still accepted and does nothing. Demands take `direction` and `leaveAt` the same
way; a Return demand answers `arrivalWindowStart` / `End` as `null`. `POST /commute-demands` on a Going
demand takes `returnDemand: {leaveAt}` and also saves the ride back (places swapped, same days and
preferences): both or neither, and the answer adds `returnDemand` (the second demand in full). Each
carries `pairedDemandId`, cleared when the other is deleted; after that they are separate.

**Seat requests.** A passenger's seat request (`POST /commutes/{commute}/seat-requests`,
`GET /seat-requests/{seatRequest}`) carries `commute.direction` and `commute.returnCommute`:
`{id, departureLocal (HH:MM), daysMask, runsOnRequestedDays[] (weekday bits, recurring), trialTripId
(the Return's day on the same date, trial), myStatus (booked · pending · waitlisted · null),
seatPricePiastres, seatsAvailable}`, only while the Return is published. `seatsAvailable` is the free
seats on the Return's next day among her days (recurring) or on `trialTripId`'s day (trial); `0` when
full (a request then becomes a waiting-list application), `null` when no such day is scheduled. A
waiting-list application (`kind: waitlist_application`) carries `returnCommute` the same way. Any
non-null `myStatus` hides the "Need a ride back too?" card.

**Who rides both ways.** The driver's rows carry `alsoOnLinked` (`booked` · `pending` · `null`): she
holds a seat or an open request on the linked commute on the same day (recurring: the same weekdays).
On `GET /driver/seat-requests` and the driver's view of a seat request,
`GET /driver/seat-requests/{seatRequest}/route-preview` and `GET /driver/bookings`. The driver's booking rows also carry **`linkedBooking`** when `alsoOnLinked` is
`booked`, for the Passenger screen's "On your return too" row: `{bookingId, commuteId, direction,
pickupLabel, pickupEtaLocal (HH:MM), daysMask (her weekdays on a recurring seat, else null), tripDate
(a one-day seat, else null)}`; `null` otherwise. Passengers never get it.

**The linked commute on a driver day.** Day rows the driver reads (`GET /driver/trips`, `GET
/driver/home` `nextRun` and `laterThisWeek[]`, and `upcomingTrips[]` on his own `GET /commutes/{commute}`)
carry **`linkedCommute`**: `{id, direction, status, tripId, departureLocal, promisedArrivalLocal,
estimatedArrivalLocal, completedAtLocal}` for the other commute of the pair in any live state (drafts too). `completedAtLocal` (`Y-m-d H:i:s`) is when that day's drive ended, or `null` until it has (H16 "Morning drive done · arrived 7:54 AM"). The day
fields (`Y-m-d H:i:s`) are that commute's day on the **same date**, and all `null` when it doesn't run
that date (or that day is cancelled). `linkedCommute` is `null` when the commute isn't linked.

**Notifications.** Every notification about a commute, a day or a booking carries `data.direction`.
`match_found` on a Return says "leaves at 5:10 PM".

#### `DELETE /commutes/{commute}` — active, profile complete

On a draft this discards it (an unverified driver may). On anything else see **Delete** in the Manage sheet
above: both directions are archived with Undo, and the riders are told and freed after the window.

---


#### The commute-offer shape

| Field | Meaning |
|---|---|
| `id`, `status` | `DRAFT` · `AWAITING_VERIFICATION` · `ACTIVE` · `ARCHIVED` (BC-11, 2026-11-28). `PUBLISHED` and `PAUSED` are gone: a published trip is `ACTIVE`, and whether it takes riders or drives is in `intake` and `operation`. |
| `intake` | Can new riders ask? `OPEN` · `PAUSED_FOR_FEE` (the YuGo fee is overdue: new requests answer `409 COMMUTE_NOT_TAKING_REQUESTS`, booked drives go on) · `PAUSED_FOR_PAUSE` (a pause is scheduled from `pausedFrom`; drives go on until then). Search, demand matching and `POST /commutes/{commute}/seat-requests` only take an `ACTIVE` · `OPEN` · `RUNNING` trip. |
| `operation` · `operationReason` · `pausedFrom` | Do drives happen? `RUNNING` · `PAUSED` (by the driver, from `pausedFrom`, a Cairo date; `operationReason` is `null`) · `STOPPED` with `operationReason` `licence_expired` · `vehicle_suspended` · `driver_suspended` · `account_suspended` · `by_staff` · `gender_review` · `debt_unpaid`. A trip that does not drive is hidden from search, so a new request on it answers `404`; the driver's answers on it (`/approve`, `/waitlist`, `/counteroffer`) answer `409 COMMUTE_PAUSED`. |
| `commuteType` | `recurring` · `one_time`. |
| `direction` | `going` · `return`. |
| `returnOfCommuteId`, `goingCommute` | On a Return linked by the one setup (D-05): the Going commute's id, and `{id, status, promisedArrivalLocal (HH:MM), daysMask}`. `null` on a Going or unlinked Return, and once either side is deleted. |
| `returnCommute` | On a Going commute: its Return, `{id, status, departureLocal (HH:MM, the shared leave time or the next day's), daysMask}`, in any live state for the driver (drafts too). A passenger sees it only while the Return is `PUBLISHED`. |
| `returnCount` | "· 3 rides back": how many days of that way back she can still book in the next 7 days (scheduled, a seat free). `0` when there is no linked way back. |
| `vehicleId`, `seatsTotal` | `seatsTotal` is bookable seats, already excluding the driver. Both can be `null` on a draft. |
| `seatPricePiastres`, `currency` | RAFEEQ's seat price; `currency` is always `EGP` today. `pricePerSeatPiastres` is a deprecated alias with the same value (DISCOVER-15). |
| `maxDetourMinutes` / `maxWalkMinutes` | **RAFEEQ's** limits, the same on every commute (C-1, COM-31): two tiers (COM-40). On your way: point within 1.5 km, up to 10 min for her, up to 20 min for the whole trip. A bit far: within 3 km, 15 min and 30 min. `maxDetourMinutes` is the outer limit, 30. `detourTiers` on `GET /commutes/options` has every number. Read-only — sending either when creating or revising a commute is refused with `422`. |
| `audience`, `minTrustLevel` | Who may join. |
| `allowsCustomPickup` | **Defaults to true.** Only decides whether a confirmed passenger may ask to move their pickup. |
| `routePolyline`, `routeDistanceMeters`, `routeDurationSeconds` | Computed at publish from the driver's start to his end; the suggested points are not stops (item 51). `routePolyline` is that road as a Google encoded polyline, refreshed every 7 days; `null` on a draft and whenever the stored road is older than 30 days (then draw it from Google yourself). Distance and duration are `null` on a draft and stay as published. **Only ever returned to the commute's own driver.** |
| `createdAt`, `updatedAt` | UTC timestamps. `updatedAt` changes on every saved step. |
| `formStep` | The form step the driver stopped at, 1 to 5, sent on `PATCH` to a draft. `null` until sent. Stored only; use `missing[]` for what's still needed. |
| `publishedAt`, `pausedAt`, `pausedMessage`, `archivedAt` | `pausedAt` is when `operation` left `RUNNING`. Every `operationReason` is automatic or a staff decision, so show the right copy. `by_staff` means YuGo staff stopped it from the dashboard: show "Paused by YuGo" with `pausedMessage` (staff's text, in the language they wrote it; `null` for every other reason). Only staff resume it: Resume and Publish answer `409 COMMUTE_INVALID_TRANSITION` with `fields.operationReason: ["by_staff"]`; hide the Resume button. `licence_expired` means her licence lapsed (COM-26): she can resume after the renewed licence is approved. `driver_suspended` means staff suspended her driving only (PROF-27): Resume answers `403 DRIVER_NOT_ELIGIBLE` and Passenger mode still works. `account_suspended` means staff suspended her account (F1-3); once it is lifted she resumes the commute herself. `debt_unpaid` means a week's YuGo fee missed two Fridays (PAY-45); `intake` is then `PAUSED_FOR_FEE` too. Show the debt screen: paying sets `intake` back to `OPEN`, and she resumes the drives herself. |
| `missing[]` | What still has to be done before it can be published. Drive the wizard from this. The values are `origin`, `destination`, `schedule`, `vehicle`, `one_time_single_date`, `promisedArrivalTime` (a Going day without one) and `promisedDepartureTime` (a Return day without one). |
| `locations[]` | `{id, type, lat, lng, address, placeId, nearPlaceId, nearLabel, nearDistanceMetres, sequence}`; type is `origin` · `pickup` · `dropoff` · `destination`. |
| `schedule` | `{daysMask, departureTime, timezone, startDate, endDate, generatedUntil}`. `generatedUntil` is **how far ahead bookable days currently exist**, rolled forward daily — not the end of the commute. |
| `weekdays[]` | One row per weekday, to refill the form from a draft: `{weekdayBit, promisedArrivalTime, departureTime, departureIsComputed, seatsTotal}`. A commute made before arrivals existed has `promisedArrivalTime: null` and `departureIsComputed: false`, so ask for the arrival when refilling. `seatsTotal` is `null` when the day follows the commute. |
| `rules` | The trip's ride rules (D-31): `{whoCanRide: everyone|women_only, noSmoking, acOn, quiet, smallBags}`. Send any of them on `POST /commutes` and `PATCH /commutes/{commute}` (`audience` is no longer accepted); a new trip starts from `GET /account/ride-rules`. Changing them on a live trip sends `ride_rules_changed` to its booked riders. |
| `upcomingTrips[]` | The next generated days (4.7). |

## 4.6 Search, demands, saved searches

> A passenger finding a commute, saving a search, or registering demand where nothing runs yet.
>
> **Screens** 10 · 11 · 12 · 18 · 42 · **Shapes** the match result, at the end of this chapter · `person` in 5

#### `GET /search/commutes` — active, profile complete

**Query:** `origin[lat,lng]`, `destination[lat,lng]`, `daysMask`, `arriveBy` (`HH:MM`, her own clock: a trip fits
when its promised arrival that day is between this time minus 30 minutes and this time; leave it out for any time),
`maxWalkMinutes` (0–45, optional, default 10), `maxDetourMinutes` (0–45, optional, default 15),
`seatsNeeded`, `audiencePreference`, `womenOnly`, `flexibilityMinutes` (0–60),
`wantsReturnTrip`, `rules[]`, `tier`, `minRating`. `womenOnly` and `wantsReturnTrip` take `true` /
`false` or `1` / `0`. Optionally `origin[label]`, `origin[placeId]`,
`destination[label]`, `destination[placeId]` — they change nothing about the search; they are kept
on her recent search so the row can say "New Cairo → Smart Village" (DISCOVER-8).

**Some dates (P-05):** `dates[]` (1–5 `YYYY-MM-DD` on Cairo's calendar, today to 90 days ahead,
consecutive or not) instead of `daysMask`; only trips on those dates come back. More than 5 answers
`422 TOO_MANY_DATES`. A seat request from such a search is one `one_ride` request per date.

**Result card (P-06)** adds `fit {summary[], label, days[] {date, weekday, state: seat|full|no_drive},
daysWithSeat, daysAsked}`, `instantBook`, `isNewDriver` and `walkMinutes` with `walkIsEstimate: true`.
`summary` holds at most 2 codes, in order: `shortest_walk` · `earliest_arrival` · `cheapest` ·
`all_your_days` · `your_days:{n}` · `full_on_your_days` · `waiting_list`. `label` is `best_walk` (one
result at most: the shortest walk with a seat) · `every_day` · `waiting_list` · `cheapest` ·
`your_morning_driver` (way-back searches: the driver of her booked morning ride) · `null`. For a
weekly search the asked dates are the next date of each asked weekday. `instantBook` is whether she
would be booked at once (P-12). `isNewDriver`: no visible ratings yet, show "New". The walk is an
estimate, never a route call per result.

**Nothing found (P-07):** `meta.nearestAlternative` is `{count, arriveByLocal, leaveAtLocal,
minutesLater}` for the first of +30 and +60 minutes that has trips ("2 trips arrive by 8:30 AM ·
Thirty minutes later"), else `null`. On a way-back search it moves `leaveAt` instead.

#### `GET /search/commutes/preview` — active, profile complete

The live line on the search sheet (P-05b): the same query as `GET /search/commutes` →
`{route {km, minutes, polyline} | null, count}` ("Rehab City → Smart Village · 27 km · about 52 min ·
Show 5 trips"). The route is cached per pair of ends and the count per criteria (5 minutes, cooled when
supply near her start changes), so a repeat costs no provider call. Debounce changes by 300 ms.

**Area search (2026-11-14):** send `origin[areaPlaceId]` and/or `destination[areaPlaceId]` (a place with
`isArea: true` from `GET /places`) to match commutes with a suggested point or route inside that area's
radius. `meta.scope` is `point` or `area`. Area searches are not kept in recent searches. Every result
carries `distanceMetres`: the shortest distance from `origin` to the commute's route or nearest pickup
point.

**Verification is NOT required here** — searching is how somebody decides whether Rafeeq is worth
verifying for. What they are *eligible* to see is decided inside the query from their own account:
a women-only commute is excluded for a non-woman before anything is scored, so you will never
receive a result they cannot then request.

Returns an array of match results — see 4.6, which explains the score breakdown.


#### `GET /search/commutes/browse` — active, profile complete · paginated

Discover before she types her places (interim: no product rule covers it). Every commute she may
request, **soonest next day first**, one card per commute. No points, so the cards are the search
card with `meetingPoint`, `dropOffPoint`, `score`, `tier`, `detourMinutes` and `extraMinutes` set
to `null` and `otherDays: []`. Optional filters: `womenOnly`, `tier`, `daysMask`. Not saved to recent
searches.

#### `GET /commutes/{commute}/public` — active, profile complete

**A commute as a passenger reads it** (DISCOVER-1): the detail screen (B01 → B07, F3P-21 → 23) and
the request screen (B02, F11). Same eligibility as the search — a commute she may not see, or one
that is not published, answers `404`. A women-only commute is shown to everybody, flagged.

| Field | Meaning |
|---|---|
| `commuteId`, `status`, `commuteType`, `direction`, `audience`, `womenOnly`, `seatsTotal` | |
| `seatPricePiastres` | The current seat price. Each day's own frozen price is on `upcomingTrips[]`. (`pricePerSeatPiastres`: deprecated alias.) |
| `allowsCustomPickup`, `maxPointDistanceMetres`, `maxDetourMinutes` | Whether she may drop her own pin, and the outer limits it is checked against: 3 km from the route and 30 min for the whole trip (COM-40). Preview a pin with `POST /commutes/{commute}/pickup-preview`. |
| `detourTiers` | `{onWay: {pointMeters, requestMinutes, tripMinutes}, far: {...}}` — 🟢 1500 m / 10 / 20 and 🔴 3000 m / 15 / 30 today. Draw the green area from `onWay.pointMeters` and the red ring from `far.pointMeters` (= `maxPointDistanceMetres`). A point in the red ring can be sent like any other ("A bit far"); beyond it, it can't. Distance is a straight line to the route polyline. |
| `schedule` | `{daysMask, departureTime, timezone, startDate, endDate}` — **the days it runs** ("Every Sun · Tue · Thu"). |
| `route` | `{start, end, distanceKm, durationMinutes, polyline, isTrimmed}`. 🔒 **Before she holds a confirmed seat the line is trimmed ~1 km at each end** and `start` / `end` are `{label, lat, lng}` of the trimmed ends, labelled by **area only** ("Nasr City"); `isTrimmed: true`. Once she has a confirmed booking on it, the whole line (`isTrimmed: false`). `distanceKm` / `durationMinutes` are the whole run's ("27 km · about 52 min"). `polyline` is the published road (start → end) as a Google encoded polyline, or `null` when the server has none younger than 30 days: then draw it from Google between `start` and `end`. |
| `pickups[]` / `dropoffs[]` | The driver's suggested points, in road order: `{id, label, lat, lng, estimatedTime}`. **`id` is the `suggestionId` a seat request takes.** `estimatedTime` is `HH:MM:SS` on the commute's clock from the usual departure. Empty arrays when the driver gave none (B07) — her own pin is always the other way to choose. |
| `upcomingTrips[]` | The next up to 20 days: the `otherDays[]` item of a match result (`id`, `tripDate`, `departureAt`, `departureLocal`, `promisedArrivalAt`, `promisedArrivalLocal`, `seatsAvailable`, `myStatus`, `overlapsBooking`) plus that day's `seatPricePiastres` and **`pointTimes[]`** — `{pointId, estimatedAt, estimatedLocal}` for each suggested point on that day (use these, not `estimatedTime`, once she picks a day). `promisedArrivalLocal` (`Y-m-d H:i:s`) is filled on **every** day that has a promise, booked or not (item 59). It is `null` on a Return (timed by `promisedDepartureLocal`, with `estimatedArrivalLocal`) and on a day generated without a promise; show `estimatedArrivalLocal` there, never "—". |
| `requestEligibility` | `{canRequest, reason}` — whether she may ask for a seat on this commute. `reason`: `null` · `women_only` · `gender_not_set` · `own_commute` · `already_requested` · `account_restricted` (riding suspended for debt). Disable **Request Seat** with the reason when `canRequest` is `false`. A hint: `POST /commutes/{commute}/seat-requests` still makes the same checks. Per-day standing stays in `upcomingTrips[].myStatus`. |
| `vehicle` | As on a match result. 🔒 No plate (BC-16: the plate is sent only on a confirmed booking from 00:00 Cairo on the ride's date). |
| `rules` | P-09: the trip's ride-rule chips, a list of `quiet` · `no_smoking` · `ac_on` · `small_bags` · `women_only` (D-31). Was an object. |
| `driver` | A `person` (5.1) plus, on this page only (owner decision P2.6 B, Q-1): `fullName` ("Nour Hassan ✓"), `drivingSince` (`YYYY-MM`, her first trip live), `isNew` and `joinedMonth` (`YYYY-MM`, "New on YuGo · joined Oct 2026"), `checks[]` (`government_id` · `driving_licence` · `vehicle`), `onTimeRate` (`null` → hide). |
| `days[]` | Each weekday `{weekday (sat … fri), state, nextDate}`: `seat` · `full` · `no_drive` ("Mon & Wed: Nour doesn't drive · Thu: full"). |
| `instantBook` | P-12: `true` when the driver books riders who fit at once and **this** passenger qualifies (verified, rating ≥ 4.5 or none yet). Show "Books at once" and **Book now** for a pickup at one of the driver's stops. |
| `linkedReturn` | Only when the driver linked an active way back: `{commuteId, leaveAtLocal, daysMask, pricePiastres, days[]}`; show the ride-back switch, **off** by default, and send `withReturn: true`. `null` → no switch. |
| `returnCount` | "· 3 rides back": the same count as on a search result: days of the linked way back she can still book in the next 7 days. `0` without one. |
| `pickup` | With `?pickupId=` (one of the driver's stops) and optional `?originLat=&originLng=`: `{stopId, label, walkMinutes, walkIsEstimate, pickupLocal}`, the pickup the search proposed. `null` otherwise. |
| `reviews` | A-09: `{summary: {average, count, tags[]}, items[]}`, the latest 2 reviews in the shape of `GET /commutes/{commute}/reviews` (first names, `relativeDate`). |
| `price` | `{pricePiastres}`. |

#### `GET` / `POST` / `PATCH` / `DELETE /commute-demands/{demand}`, `GET /commute-demands/{demand}` — active, profile complete

A saved request for when nothing matched. The platform tells the passenger when something turns up.

🔒 **No endpoint, at any access level, returns one passenger's demand to anybody else** — drivers
included. A driver publishes a journey; the platform finds the passenger. That asymmetry is what
stops Rafeeq being an auction on people.

**The response, in full (TRIPS-16).** `POST`, `GET` (list and one) and `PATCH` all return this shape:

```json
{ "id": "01…", "status": "ACTIVE",
  "origin": { "lat": 30.06, "lng": 31.49, "label": "Rehab Gate 2", "placeId": "01…" },
  "destination": { "lat": 30.07, "lng": 31.02, "label": "Smart Village B6", "placeId": null },
  "commuteType": "recurring", "daysMask": 31,
  "arrivalWindowStart": "07:30:00", "arrivalWindowEnd": "08:00:00", "flexibilityMinutes": 15,
  "maxWalkMinutes": 10, "maxDetourMinutes": 15,
  "audiencePreference": "women_only", "womenOnly": true,
  "rules": ["nonsmoking", "quiet", "ac"], "tier": "comfort",
  "matchCount": 3, "wantsReturnTrip": false,
  "expiresAt": "2026-12-01T00:00:00+00:00", "createdAt": "2026-11-02T08:00:00+00:00" }
```

- **The window is her PICKUP time.** `arrivalWindowStart`–`arrivalWindowEnd` is compared with when the car reaches her meeting point (`meetingPoint.estimatedLocal` on a match), widened by `flexibilityMinutes` on each side — not with the commute's departure or its arrival. The same applies to `GET /search/commutes`.
- **A single time is fine:** `"08:00:00"`–`"08:00:00"` with `flexibilityMinutes: 30` matches exactly like `07:30:00`–`08:30:00`. `HH:MM` is accepted too and comes back as `HH:MM:SS`. With `flexibilityMinutes: 0` the card shows just the time.
- **`maxWalkMinutes` / `maxDetourMinutes` are optional** on a demand: left out, 10 and 15. The values used come back.
- **Same From and To is refused:** ends closer than 300 m, or the same `placeId` → `422` with `fields.destination`.
- **There is no `paused` field in the response**: a paused demand reads `status: "PAUSED"`. `paused` is only sent, in the `PATCH` body.
- **Women-only: send `womenOnly: true` only.** The server sets `audiencePreference: "women_only"` with it. The chip is on when `womenOnly` is `true`. Only a woman may set it: anyone else gets `422` with `fields.womenOnly`.
- `audiencePreference`: `women_only` · `any_verified`.
- **Rule keys** (`rules[]`), confirmed: **Non-smoking → `nonsmoking`, Quiet → `quiet`, A/C → `ac`**. Also accepted: `nofood`, `luggage`, `front`, `music` ("Music on"); the beta's chips use the first three plus `nofood` (PROF-29).

| Field | Meaning |
|---|---|
| `status` | `ACTIVE` · `PAUSED` · `EXPIRED` in the list (`GET` never returns `CANCELLED`; a deleted demand is gone). `MATCHED` is not used: a demand stays `ACTIVE` and keeps matching until she pauses, deletes or it expires. An `EXPIRED` demand comes back with `{paused: false}` or a full edit, as `ACTIVE` with a fresh `expiresAt`. |
| `flexibilityMinutes` | How much the arrival window can bend. |
| `wantsReturnTrip` | Recorded; return-leg matching itself is not built yet. |
| `origin` / `destination` | `{lat, lng, label, placeId}` (DISCOVER-9). Send `label` and `placeId` with each end in the `POST` / `PATCH` body; an end sent without a label is named after the nearest catalogue place within 500 m (and keeps its `placeId`), or stays `null`. **When `placeId` is set, `label` comes in the request's language** (the place's English or Arabic name); otherwise it is the text she saved. Same on `/home` → `demandAlert`. |
| `womenOnly`, `rules[]`, `tier` | Her preferences — the search's own fields, sent and returned the same way (DISCOVER-9). **The alerts this demand sends honour them.** |
| `matchCount` | "3 matching commutes this week" (DISCOVER-10): the different commutes matched to this demand that are **still published and run in the next 7 days**. **Already right in the `201` / `200`**: the first match runs during the request. |

**`PATCH /commute-demands/{demand}`** (S-4, BOOK-06) — two shapes:

- `{ "paused": true }` alone **pauses** it: nothing is notified until `{ "paused": false }`, which
  matches it again at once and gives it a fresh `expiresAt`. Nothing else changes.
- The whole request again — exactly the `POST` body — **replaces** it (matched again, fresh
  `expiresAt`), with `paused` optional beside it.

**Watching is idempotent (P-08):** a `POST` with the same ends (to ~100 m), days and window as one of her demands answers **`200` with that demand** (a new one is `201`); a `PATCH` that would make it equal another one cancels the edited demand and answers the other. `409 DEMAND_EXISTS` is no longer sent.

**`state`** is `watching` · `paused` · `stopped` (expired or stopped by her); **`endedAt`** is when it stopped, else `null`; "Until 25 Dec" is `expiresAt`.

**Watch the way back (P-08, P3.4e, P5.6g):** `POST /commute-demands {flipFromSeatRequestId}` or `{flipFromBookingId}` saves the reversed route, a way-back (`direction: return`) demand from her drop-off to her pickup area on that ride's days. `404` for somebody else's ride. The `match_found` push carries `data.criteria` (JSON of the demand's search) so the app opens its results.

**`GET /commute-demands/{demand}`** — one demand, the same shape with `matchCount`. Owner only; `404` for anyone else's or a deleted one.

A cancelled demand, or somebody else's, answers `404`. 🔴 **The budget is gone** (S-2, decision C11):
the price is RAFEEQ's, so there is nothing to budget against; an old client that still sends
`budgetMonthlyPiastres` is ignored.
| `expiresAt` | When it stops looking. |

`DELETE` cancels rather than deletes — the row is why a notification was sent, and erasing it
would leave notifications pointing at nothing.

#### `GET /matches` — active, profile complete, paginated

Commutes found for the caller's demands, newest first.

| Field | Meaning |
|---|---|
| `score` | ⚠️ **An integer here, an object on search.** On `/matches` (and Home's `topMatches`) it is the total **when the match was found**, e.g. `64`; only the total was stored, so there is no breakdown. On `GET /search/commutes` it is `{total, overlap, schedule, …}`, worked out now. Read `score` as a number here and `score.total` on search. |
| `demandTitle` | "New Cairo → Smart Village": the demand's two ends, in the request's language when they are catalogue places; `null` when an end has no label → "Matches your demand". |
| `originLabel` / `destinationLabel` | Where it goes. Origin and destination only — the intermediate stops are other passengers' meeting points. |
| `departureTimeLocal` / `timezone` | Local wall clock plus zone. |
| `seatPricePiastres`, `audience`, `driver`, `vehicle` | As on a search result, with the same restraint. `driver` is now the full `person` (with `rating`, `ratingCount`) plus `completedTrips`; `vehicle` adds `colour`, `tier`, `hasAc`. |
| `deliveredAt` / `clickedAt` | `deliveredAt` is set once notifications exist (Phase 12). `clickedAt` is when she first opened the match — see below. |
| **The match-result fields** (DISCOVER-11) | `tripId`, `tripDate`, `departureAt`, `departureLocal`, `promisedArrivalAt`, `promisedArrivalLocal`, `daysMask`, `seatsAvailable`, `womenOnly`, `meetingPoint`, `dropOffPoint`, `rules`, `otherDays[]`, `myStatus`, `overlapsBooking` — the same meaning as on a search result below. The day is the commute's **soonest upcoming day on the demand's weekdays**; the points are the commute's stops nearest the demand's own origin and destination. `null` (and `otherDays: []`) when no such day exists right now. |

#### `POST /matches/{match}/opened` — active, profile complete

**Call it when she taps a match** (a `topMatches[]` row on Home, or a row of `GET /matches`). No body.
Stamps `clickedAt` the first time and returns the match; a second call changes nothing. `404` for a
match that is not on one of her own demands.

🔴 **This is what makes Home's `demandAlert.newMatchesCount` go down.** "New" means "not opened yet";
without this call every match stays new forever.

#### `GET` / `POST` / `DELETE /saved-searches/{search}` — active, profile complete

**POST request:** `title`, `filters{...}` — the same shape the search endpoint accepts.

Returns `id`, `title`, `filters`, `createdAt`. The dedup signature is internal and not returned.

#### `GET` / `DELETE /me/recent-searches` · `DELETE /me/recent-searches/{search}` — active, profile complete

The chips to show **on search-field focus**, plus the `Clear All` behind them (Feature 03 v5 §3).
Account-synced: she searched on the bus, and the list is there on a new handset.

Nothing creates these explicitly — **running a search records it**. There is no POST.

| Field | Means |
|---|---|
| `criteria` | The search, in the exact shape `GET /search/commutes` accepts. **Tap = send this object straight back.** Values are properly typed (`daysMask` is a number, not `"62"`), whatever the query string that produced them looked like. |
| `searchedAt` | When she last ran it. **The list is ordered by this**, newest first. |
| `firstSearchedAt` | When it first appeared. Retention is measured from here. |
| `id` | Send it to `DELETE /me/recent-searches/{search}` to remove **that one row** (DISCOVER-8). Somebody else's id answers `404`. Returns `{ "deleted": true }`. |
| `matchCount` · `routeMatchCount` | P-03, both in one call: trips matching the whole search (route, time, days), and trips on the same route at any time and on any day. The Home switch "My usual time · Any time" picks which one to show. Counted at most every 5 minutes (`search.count_cache_seconds`) and again as soon as supply near her start changes. |
| `demandId` | The watch on this route (P-08), or `null`. |
| `daysMask` · `arriveByLocal` · `leaveAtLocal` · `direction` | The search's days, its arrive-by time (`HH:mm`, `null` on a leave-at search), its leave time (`HH:mm` or `null`), and `going` · `return`. |
| `criteria.origin` / `criteria.destination` | `{lat, lng, label, placeId}` (DISCOVER-8). `label` is what she sent with the search, else the nearest catalogue place within 500 m, else `null`. The search accepts and ignores `label` / `placeId`, so the object still goes straight back. |

🔴 **One row per route** (P-03): searches with the same start and end are one row, with the latest
criteria. At most **10** rows are returned; at most **20** searches are kept.

🔴 **`DELETE` clears history and nothing else.** v5 says it twice, and it matters: her **saved
searches** (`/saved-searches`) and her **private demands** (`/commute-demands`) survive. They are
things she deliberately made — one she named, the other makes the platform notify her — and a button
that erased them because she wanted her search box tidy would delete work she cannot get back.
Returns `{ "cleared": n }`.

🔴 **And searching creates neither of those.** v5: "search alone doesn't create a demand", "do not
auto-save demand". If you want a demand, post one.

> 🔒 No user id and no filter on any of these calls, and nothing anywhere reads another person's
> list (the single-row delete is scoped to her own). What is in here is where somebody lives and where she works, with timestamps — so it is
> hers only, erasable in one call, and it ages out by itself after **90 days** measured from
> `firstSearchedAt`.

#### `GET /places` — signed-in

**Query:** `q`, `lat`, `lng`, `radiusMetres` (100–50,000), `limit` (1–20, default 20).

The shared place catalogue. Only needs a signed-in account — a passenger looking for a meeting
point has no reason to be verified first. Returns `id`, `name`, `nameAr`, `type`, `lat`, `lng`,
`city`, `district`. `city` and `district` follow `Accept-Language` (`Rehab`, `Cairo` in English;
`الرحاب`, `القاهرة` in Arabic). Pick `name` or `nameAr` yourself.

🔎 **Search by name** (`q`): finds the place **wherever it is**. `lat` + `lng` only decide the
order and add `distanceMetres`; they do not hide far places. Order: names that **start with** `q`,
then names that **contain** it, then places that only match by **area** (district or city, also by
the English area name, so `q=rehab` finds places in الرحاب); nearest first inside each group, then
the most used. Arabic spelling variants match (`ا/أ/إ/آ`, `ه/ة`, `ي/ى`, tashkeel ignored). Send
`radiusMetres` with `q` only if you want to limit by distance: the matches inside it then come
nearest first.

🔴 **Reverse lookup for a dropped pin** (DISCOVER-12): send `lat` + `lng` **without `q`** and you get
the places nearest that point, **closest first**, each with `distanceMetres`. Use the first one's
`name` as the pin's `label` on a seat request (let her edit it). Empty when nothing is within
`radiusMetres` (default 5 km).

#### `GET /places/popular?lat=&lng=` — signed-in

"Popular on YuGo · Smart Village · 6th of October · 18 rides" (P-02). Up to 3
`{placeId, label, areaLabel, lat, lng, rideCount}`, most rides first. `rideCount` counts published trips
that start within `search.popular_radius_meters` (5 km) of the point and end at that place. Built
nightly (`places:build-popular`, 02:30 Cairo); show it only when she has no recent searches. When
nothing is popular near her it answers up to 4 **starter places** instead, the ones the admin keeps under
Configuration → Starter places: the same shape with `placeId: null` and `rideCount: null`. Title the
section "Where people go" when `rideCount` is null and leave the count out of the line. `[]` only when
the admin has switched every starter place off.

#### `GET /me/places` · `POST /me/places` · `PATCH /me/places/{place}` · `DELETE /me/places/{place}` — active, profile complete

Her saved places (P-04): `{id, kind: home|work|other, name, label, areaLabel, lat, lng, placeId}`,
Home first, then Work, then the rest. `POST` needs `kind`, `lat`, `lng` (and takes `name`, `label`,
`areaLabel`, `placeId`; `name` defaults to Home, Work or Place). `PATCH` renames, moves the pin or
changes the kind. At most one `home` and one `work`: a second answers
`409 PLACE_KIND_TAKEN` with `fields.placeId` of the one already saved, so the app can offer to
replace it. Synced across her phones, never shown to anybody else and never used in a person
object. Home is where the leave-now walk starts on a going ride, Work on a way back. Somebody else's
id answers `404`.

#### `GET /places/suggestions` — signed-in

YuGo's own points, learned from what people really pick. **Show them first; call Google only when
this returns nothing.** Two ways to call it:

| Call | Use it for |
|---|---|
| `?lat=&lng=&kind=start\|end\|pickup\|dropoff&limit=8` | "Suggested near you" before she types: rows within 5 km of `lat` / `lng` (her location or the map centre), nearest first in 300 m steps, then the ones used for that `kind` (`start` / `pickup` = getting in, `end` / `dropoff` = getting out), then the most used. |
| `?q=&lat=&lng=` | While she types. Matches the name in English and Arabic, ignoring case and Arabic letter forms (`ا/أ/إ/آ`, `ه/ة`, `ي/ى`, tashkeel). `lat` / `lng` are optional and only order the results (within 50 km). **An empty list means "ask Google now".** |

`lat` + `lng` are required without `q`. `limit` 1–20, default 8. The answer is a list, each item in the
point shape you already send:

```json
{ "id": "01JD…", "kind": "commute_point", "label": "Ring Road, Rehab exit", "lat": 30.0624, "lng": 31.4914,
  "googlePlaceId": null, "area": { "placeId": "ChIJ…", "name": "Rehab", "city": "Cairo" },
  "distanceMetres": 140, "uses": 12 }
```

Send `lat`, `lng`, `label`, `googlePlaceId` and `area` back on the commute, demand, seat request or
pickup change exactly as given: **no Google call** (no Autocomplete, no Place Details, no reverse
geocode). `label` follows `Accept-Language` when both languages are known. `kind` is
`commute_point` (a published commute's start, end or suggested point), `google_place` (a place
somebody chose from Google search) or `shared_pin` (a spot 3 or more different people dropped a pin
within 50 m of). Don't show `kind`; it's for your logs.

🔒 **How the list is built (no new call from the app):** every point the app already sends on a
**published** commute, a demand, a seat request or a pickup change is counted on the row within 30 m,
or creates one. A pin she dropped herself stays **hers**: it is only shown to others once **3
different people** picked a point within 50 m, at the centre of those pins, named by a label at least
2 of them typed (otherwise by the area). Google coordinates are kept at most 30 days: a place used
in the last 30 days gets fresh coordinates from Google, others leave the list until somebody picks
them again.

---


#### The match-result shape

| Field | Meaning |
|---|---|
| `commuteId` | The commute. |
| `tripId` / `tripDate` | **The specific day this card matched on** — the soonest that fits. This is what you pass as `scheduledTripId` for a trial. |
| `departureAt` / `departureLocal` | The instant, and the wall clock to display. |
| `promisedArrivalAt` / `promisedArrivalLocal` | "07:00 → arrive 08:10" (DISCOVER-2): the arrival the driver **promised at the end of his route** that day. `null` when none was promised — not "any time". Where *she* gets out is `dropOffPoint.estimatedArrival*`. |
| `daysMask` | **The days the commute runs** (DISCOVER-3) — "Sun · Tue · Thu". Not the same as `tripDate` + `otherDays`, which are only the days that fit this search. |
| `seatsAvailable` | On that day. |
| `isFull` | `true` when that day has no seat left. 🔴 Search **keeps full commutes** (BOOK-18, BOOK-33): the action on such a card, or on any day where `seatsAvailable < seatsNeeded`, is **Request to Join Waiting List**. Cards whose day has room come first; a commute with any open day shows that day on the card. `otherDays[]` items carry `isFull` too. |
| `seatPricePiastres` | Snapshotted on the day — a later price change does not move it. **The one name for the seat price everywhere** (DISCOVER-15); `pricePerSeatPiastres` is sent beside it with the same value, deprecated. |
| `audience` · `womenOnly` | `women_only` · `any_verified`, and the same as a boolean. |
| `originLabel` / `destinationLabel` | The commute's two ends, as on `/matches`. |
| `driver` | A `person` (5.1) plus `completedTrips` from the driver profile. |
| `vehicle` | `make`, `model`, `colour`, `tier` (`standard` · `comfort`), `hasAc` — **on every result** (DISCOVER-5), so you can split results on Comfort and AC. 🔒 **No plate** — a search result has not earned it. |
| `meetingPoint` | `{lat, lng, address, walkMinutes, estimatedAt, estimatedLocal}` — where they would meet, how far she would walk, and **when the car should be there that day** (an estimate along the route; `null` without one). |
| `dropOffPoint` | `{lat, lng, address, walkMinutes, estimatedArrivalAt, estimatedArrivalLocal}` (DISCOVER-2) — the commute's drop-off point or destination nearest where she is going. |
| `myStatus` | 🔴 **Where she already stands with that day** (DISCOVER-7): `{kind, seatRequestId, bookingId}`, `kind` = `none` · `pending_request` · `counteroffered` · `waitlisted` · `booked`. Drives the single action button — never show Request Seat on a day she already asked for. A recurring request covers the weekdays she asked for. |
| `overlapsBooking` | 🔴 **The seat she already holds at the same time on another commute** (DISCOVER-6, BOOK-17): `{bookingId, driverFirstName, departureLocal, arrivalLocal}`, or `null`. When set, the only action is **Request to Join Waiting List**. |
| `score` | The breakdown, below. |
| `detourMinutes` | What this passenger would add to the driver's run. |
| `rules` | The trip's ride rules, `{whoCanRide, noSmoking, acOn, quiet, smallBags}` (D-31). On every result (DISCOVER-5). |
| `otherDays[]` | The other days of the same commute that also fit — `{id, tripDate, departureAt, departureLocal, promisedArrivalAt, promisedArrivalLocal, seatsAvailable, myStatus, overlapsBooking}` (`departureLocal` for the date chip, DISCOVER-3; the standing fields are per date). **One commute is one card**, not twenty near-identical ones. |

🔒 **No route polyline.** A passenger deciding between commutes needs the meeting point, the time
and the price. The full road a driver takes every day, handed to anyone who searches, is a movement
pattern nobody agreed to publish.

**The score is designed to be shown, not trusted.** A passenger choosing between two commutes
deserves to see *why* one ranked above the other:

| Component | Max | What it measures |
|---|---|---|
| `overlap` | 30 | How much of their route runs along the driver's. |
| `schedule` | 25 | How well the departure fits the arrival window. Decays over 30 minutes; half an hour out scores 0. |
| `detour` | 15 | How little the driver is inconvenienced. |
| `audience` | 10 | Whether it matches the audience they asked for. **Never decides eligibility** — that is settled in the query. |
| `comfort` | 10 | How many requested rules the commute actually has. Somebody who asked for nothing gets full marks, not zero. |
| `reliability` | 10 | From the driver's record. **A driver with no history gets full marks** — starting everyone at zero would mean they are never matched, so they never build the history that would let them be matched. |
| `total` | 100 | The parts always add up to the whole. |

## 4.7 Seat requests and bookings

> Asking for a seat, the driver answering, and the booking that results — including cancelling and disputing one.
>
> **Screens** 13 · 14 · 19 · 28 · 46 · **Shapes** the seat request, the scheduled trip and the booking, at the end of this chapter

#### `POST /commutes/{commute}/seat-requests` — active, profile complete

**Request:** `commitment` (`one_ride`/`every_week`), `scheduledTripId` (**required for `one_ride`**),
`requestedDaysMask` (**required for `every_week`**), `seats` (1–4), **`pickup` (required)**,
**`dropoff` (required)**, `meetingPreference` (`gate`/`street`/`landmark`/`custom`; **optional** — left out, it is `landmark` when `pickup.suggestionId` is a driver's suggested point and `custom` for her own pin),
`customPickupPlaceId`, `introMessage` (max 500), `paymentType` (`cash`/`online`), `agreedToRules`
(**must be true**), `alternativeForBookingId` (optional), **`withReturn`** (optional, P-10), **`origin`**
(optional `{lat, lng, label}`: where she searched from, so a suggested pickup can show her walk, P-18).

**Some dates (P-05, Q-2).** Instead of `scheduledTripId`, a `one_ride` request may send `dates[]` (1–5
`YYYY-MM-DD`; more answers `422 TOO_MANY_DATES`): **one** request, echoed back as `dates`. It is answered
like a weekly one: approving books every date with a seat and puts each full date on the driver's
waiting list (`skippedDays`). `dates` is `null` on other requests.

**Both ways in one request (P-10).** When the trip page shows `linkedReturn` (the driver linked a way back),
`withReturn: true` creates **two requests in one transaction**: this one, and one on the linked Return with
the pickup and drop-off swapped, the same commitment and days (for a one-ride, the Return's trip on the same
date). Both carry the same **`requestGroupId`**, and each shows the other as `returnLeg`. The driver gets one
`seat_requested` (with `data.requestGroupId`) and answers both at once. Cancelling, expiring or declining one
ends both. A full day on the way back follows the waiting-list rule for that leg only. `withReturn` on a trip
without a linked active way back answers **`422 RETURN_NOT_LINKED`**. The response is the going request.

**From Alternatives (T-6):** send `alternativeForBookingId` with the booking she lost and leave
`pickup` and `dropoff` out. The server fills them: the pickup is the same origin
`GET /bookings/{booking}/alternatives` searched from (`meta.origin`), the drop-off is that booking's
agreed drop-off. A point you do send wins over the filled one. The booking must be hers and not
`COMPLETED`, and must have a recorded pickup and drop-off; otherwise `422` with
`error.fields.alternativeForBookingId`. Everything else is the ordinary request with the ordinary
refusals.

🔴 **`pickup` and `dropoff` are new and both are required.** This is the biggest change to this
endpoint. A request used to carry only `meetingPreference` — a hint about what *kind* of place she
would rather meet at — and no drop-off at all: the drop-off was assumed to be the end of the
driver's route. So a driver was approving somebody without knowing where to collect her, and
carrying her without knowing where she was going.

Give each point in one of two ways:

```
{ "pickup":  { "suggestionId": "01h..." },
  "dropoff": { "lat": 30.0684, "lng": 31.1015, "label": "Mehwar, Sheikh Zayed" } }
```

| Form | Use it when |
|---|---|
| `{ suggestionId }` | She tapped one of the driver's advertised meeting points — the `pickups` / `dropoffs` on `GET /commutes/{commute}`. |
| `{ lat, lng, label }` | She dropped her own pin. `label` is required: a pin with no name is unreadable on the driver's review screen and in a notification. |

Mix them freely — a suggested pickup with a custom drop-off is normal. Each point comes back with a
`source` of `driver_suggestion` or `custom_map`, and **show that difference**: a point the driver
advertised is one she has already agreed to stop at; a pin the passenger dropped is a proposal she
has not seen before.

> ⚠️ **A commute with no suggested points is still requestable.** Many are: a driver may publish
> with only a start and an end. Never block the screen waiting for suggestions to choose from —
> fall back to the map.
>
> ⚠️ **The driver's own start and end are NOT choosable as suggestions.** They are her journey
> endpoints, not places she offered to collect strangers. If she wants to meet there, drop a pin —
> it will be recorded as `custom_map`, which is the truth.

`agreedToRules` is mandatory and the moment is stored, not a flag — in a dispute what matters is
when they agreed. Expected refusals: `SEAT_UNAVAILABLE`, `BOOKING_DEADLINE_PASSED` (422 — **only**
once that day's departure has passed: the old 21:00-the-night-before cut-off is gone, R-5, so a day
takes requests right up to when it leaves), `BOOKING_ALREADY_REQUESTED` (one open request per
commute), `BOOKING_OWN_COMMUTE`, `BOOKING_RECURRING_DAYS_NOT_OFFERED`,
**`SEAT_REQUEST_WOMEN_ONLY` (403)** — a women-only commute is **shown to everybody** in search
(`womenOnly: true`, C-11, BOOK-31), and only a woman may ask; hide or disable the button for anybody
else rather than letting them hit this — and four about the two points:

| Code | Means |
|---|---|
| `SEAT_REQUEST_POINTS_SAME` | The two pins are within 200 m of each other. |
| `SEAT_REQUEST_POINTS_OUT_OF_ORDER` | This commute reaches her drop-off before her pickup — they are the wrong way round. |
| `SEAT_REQUEST_SUGGESTION_UNKNOWN` | That `suggestionId` is not one this commute advertises. |
| `PICKUP_DETOUR_TOO_LONG` | The **pair together** takes the driver further than the outer tier allows (COM-40: 3 km, 15 min for her, 30 min for the trip, admin settings). `error.fields` carries `pointMeters`, `maxPointMeters`, `addedMinutes`, `runTotalMinutes` and `maxDetourMinutes`. |

> 🔴 The detour is measured **by us**, for both points at once, against the route as published —
> never accepted from the request. Use `POST /commutes/{commute}/pickup-preview` to show the cost
> beside the pin while she is still choosing.

##### A full day, or a time she already rides: a waiting-list application (R-1, R-3, BOOK-18, BOOK-34)

🔴 **Not a refusal.** If the day she asks for is full — or, for a recurring request, **every** upcoming
day she asked for is full — or she already holds a confirmed seat that overlaps it in time on another
commute, the call still answers **`201`** with the request **`status: PENDING`** and
**`kind: waitlist_application`**. It is the driver's turn either way: his yes puts her on his waiting
list (`POST /driver/seat-requests/{seatRequest}/waitlist`), it does not seat her. Say so on her screen
("Asked to join the waiting list"), not "Seat requested". The driver is told with
`waitlist_application_received` instead of `seat_requested` (4.14).

A `seat_request` can **turn into** a `waitlist_application` while it waits — the day filled up, or
another driver confirmed her for the same time — never back. Re-read `kind` rather than caching it.

| `kind` | Means | Driver's yes | Driver's no |
|---|---|---|---|
| `seat_request` | A seat on a day with room. | `POST /driver/seat-requests/{seatRequest}/approve` (seats her) | `.../reject`, or `.../waitlist` to park her |
| `waitlist_application` | The day is full, or she rides with somebody else then. | `POST /driver/seat-requests/{seatRequest}/waitlist` (puts her on the list) | `.../reject` |

`approve` on a `waitlist_application` for a full day answers `SEAT_UNAVAILABLE`. These are the only two
values.

**One seat per passenger per time slot** (R-3, BOOK-17). She can hold a 07:05 to work and a 17:00
home on the same date, but never two seats whose times overlap, on any commutes. That is enforced
wherever a seat is given (approval, accepting a waiting-list offer, the nightly recurring
extension): the refusal is `409 BOOKING_ALREADY_BOOKED` with `error.fields.overlapsBookingId` —
**her own** booking, so you may name it to her. A switch is the exception: the old seat is given up
in the same call.

##### Asking a car that is already moving (v5 §148, §416)

🔴 **Same endpoint.** Send a `scheduledTripId` for a run that has already set off and you get one of
v5's active-ride requests — there is no separate path, and **no flag you send**: the circumstances
decide it, because a client that could declare it would be choosing which rules to be judged by.

What comes back differs in two ways, and both belong in the **separate sheet** v5 describes on the
driver's side:

| | |
|---|---|
| `requestedDuringRide` | `true`. Published on the seat-request shape so the driver's app can keep this sheet apart from tomorrow's inbox — one is a decision for this minute, the other can wait until she parks. |
| `expiresAt` | **Three minutes out**, and v5 says this is the **only countdown left in the product**. Every other timer was deliberately removed. |

**The clock is real on the server.** Approval reads `expiresAt` itself, so a driver who taps a
timed-out request gets `409 SEAT_REQUEST_NOT_PENDING` with `error.fields.expiredAt` — do not rely on
your own timer to hide it, and do not treat a late tap as a network failure.

**Two new refusals**, both `409`:

| Code | Means |
|---|---|
| `SEAT_UNAVAILABLE` + `error.fields.duringRide: ["NOT_ACCEPTING"]` | The driver turned `Receive Requests During Ride` off for this morning (`PATCH /trips/{trip}/receive-requests`, 4.9). |
| **`PICKUP_UNREACHABLE`** + `error.fields.reachability` | The car can no longer get to her. |

| `reachability` | Means |
|---|---|
| `already_passed` | The car is further along the route than her stop. **Nothing she can do** — say so, and offer her the alternatives list rather than a retry. |
| `would_break_promise` | The detour no longer fits before the arrival the people aboard were promised. |
| `detour_too_long` | Past RAFEEQ's whole-trip detour cap, on a day with no promised arrival. |
| `position_unknown` · `route_unknown` | We cannot place the car, so the answer is no. **Retrying may work** once a position arrives. |

🔴 **It is measured, never timed.** v5 forbids a fixed limit twice over, and the reason shows in both
directions: a clock would refuse her on a run crawling five minutes from her gate, and accept her on
a run that had already passed her street. So do not build a countdown of your own for reachability —
only for `expiresAt`, which is a real three minutes.

⚠️ **And an existing waiting-list offer behaves the same way.** v5: *"trip start alone doesn't
invalidate offers"* — an open offer **stays** open after the run sets off while the pickup is still
reachable, and closes as **`INELIGIBLE`** once the car has passed. In `GET /seat-offers` that reads
as "she stopped qualifying", not "the seat stopped existing" — keep showing it differently from
`CLOSED`.

#### `GET /seat-requests` — active, profile complete, paginated

The caller's own requests. See 4.7 for the shape. Everything her Requests and Waiting list cards
draw is on each row (TRIPS-12): `kind` (`seat_request` · `waitlist_application`), `availableToday`,
`pickup` / `dropoff` (`label`, `lat`, `lng`, `source`), `counteroffer` (when `COUNTEROFFERED`),
`respondedAt`, **`endedAt`** (when the request ended: `respondedAt`, or when it closed without an answer; `null` while `PENDING`, `APPROVED`, `WAITLISTED` or `COUNTEROFFERED`; use it for "Ended · shown for 7 days"), `updatedAt`, **`joinedWaitlistAt`** (when the driver put her on the waiting list; `null`
otherwise), and `commute` — `originLabel`, `destinationLabel`, **`commuteGroupId`**, `driver`
(person, first name only), `vehicle` (`make`, `model`, `colour`, `tier`, `hasAc`).

**`?status=`** (TRIPS-14): a comma-separated list, any case, e.g. `?status=PENDING,COUNTEROFFERED`
for Requests and `?status=WAITLISTED` for the Waiting list. Paging and `meta` describe the filtered
list. An unknown status → `422 VALIDATION_FAILED`. Left out: every request, as before.

#### `PATCH /seat-requests/{seatRequest}` — active, profile complete

Changes **her own pending or waiting-list (`WAITLISTED`)** request. **Request:** any of `pickup` + `dropoff` (together, the same
shape as on `POST /commutes/{commute}/seat-requests`), `requestedDaysMask` (a recurring request only, days the commute runs) and `introMessage`. Points are checked the same
way (tiers, travel order): `422 PICKUP_DETOUR_TOO_LONG` beyond the red tier. 🔴 **On a waiting-list place any change sends it back to the
driver**: the answer is `status: PENDING`, `kind: waitlist_application`, she is off the list and her open seat offers close
(`closedReason: request_changed`) until he accepts it again (owner decision 2026-11-16). Refused with
`409 SEAT_REQUEST_NOT_PENDING` once it is approved, rejected or withdrawn, and for a request sent during a live ride.
Answers the updated request.

#### `GET /seat-requests/{seatRequest}` — active, profile complete

**`returnOptions`** (P-11, detail only, never in lists): `{date, sameDriver {commuteId, leaveAtLocal, pricePiastres} | null,
count, firstLeaveLocal, minPricePiastres, covered {by: seat_request · booking · watch, id, driverFirstName} | null}` for her
ride back that day ("Ride back: Karim's request covers it"). `null` on a request that is itself a way back. Cached 5 min
per route and date.

One of her own requests, in the same shape as a row of `GET /seat-requests`. Anybody else's, or an
unknown id, is `404 NOT_FOUND`. Use it to open a request from a notification. On a `REJECTED` or `EXPIRED`
request **`alternatives`** is `{count, aroundLocal, date, earliestDepartureLocal, latestDepartureLocal}`: other rides
that day within an hour, for "2 other rides leave around 7:10–7:30" (P-14, P-17). `earliestDepartureLocal` and
`latestDepartureLocal` are `HH:MM`, `null` when `count` is 0. `alternatives` is `null` on every other status and in
lists.

#### `DELETE /seat-requests/{seatRequest}` — active, profile complete

Withdraws it, freeing the one-open-request slot. With a `requestGroupId` it **withdraws both legs** (P-15). It
also works on `COUNTEROFFERED` (her way out of a suggested pickup she doesn't want).

#### `POST /seat-requests/{seatRequest}/seen` — active, profile complete

**Answers shown once (P-16).** Call it when an answered card has been on screen. It stamps **`seenAt`** on an
answer that needs nothing from her (`APPROVED`, `REJECTED`, `EXPIRED`, `COUNTEROFFER_DECLINED`; both legs of a
group). From the next `GET /home` that answer is left out of Up next (an accepted one becomes the booked ride).
On anything that still needs her (`COUNTEROFFERED`, an open offer) or is still open it changes nothing and
answers `seenAt: null`. GETs never write. The request stays in Activity. Unseen answers from the last 14 days
show on Home right after "needs you".

#### `DELETE /seat-requests/{seatRequest}/waitlist/{weekday}` — active, profile complete

Leaves **one weekday's** waiting list (P-19, P4.4d–P4.4e). `weekday` is `sat` · `sun` · `mon` · `tue` · `wed` ·
`thu` · `fri`. The waiting list is kept **per weekday**: a rider can wait on Tuesdays only, and a weekly rider can be
booked on Sundays while she waits for Tuesdays. Her booked days are untouched ("Your Sun and Tue seats are not
affected"), and her open seat offers on that weekday close (`closedReason: request_withdrawn`).

Answers the seat-request shape with the weekdays she still waits on in `waitingWeekdays`. Leaving the last weekday of
a request that was only waiting (`WAITLISTED`) ends it as `WITHDRAWN`; a booked rider's request stays `APPROVED`.
`404 NOT_FOUND` for a weekday she is not waiting on, an unknown weekday, or somebody else's request.

#### `GET /driver/seat-requests` — active, profile complete, paginated

The driver's inbox, **newest first**. Each carries a `passenger` (5.1) and these fields only this
list has meaning for:

| Field | Meaning |
|---|---|
| `kind` | `seat_request` → his buttons are **Accept** (`/approve`), **Counteroffer** (`/counteroffer`) and **Reject** (`/reject`) (BOOK-11, COM-13). `waitlist_application` → the day has no seat for her, so his yes is **Add to waiting list** (`/waitlist`) and his no is **Reject**. Never call `/approve` on an application. |
| `hasOtherConfirmedCommute` | A bare boolean: she already holds a confirmed future seat on **another** commute. Show it as a hint ("In another commute"). Nothing is blocked on it, and nothing more is published (SAFE-18, COM-29). |
| `tripDate` · `departureLocal` | The day in view: the requested day for a trial, the next requested weekday for a recurring request. `null` when no day remains. |
| `originLabel` · `destinationLabel` | The commute this request is on. |
| `commuteStatus` · `commuteIntake` · `commuteOperation` · `commuteOperationReason` | The trip's state as on `GET /commutes/{commute}` (BC-11): `commuteStatus` `ACTIVE` · `ARCHIVED` (`DRAFT` never appears here), `commuteIntake` `OPEN` · `PAUSED_FOR_FEE` · `PAUSED_FOR_PAUSE`, `commuteOperation` `RUNNING` · `PAUSED` · `STOPPED`, and `commuteOperationReason` on a stopped one (`licence_expired`, `debt_unpaid`, …), otherwise `null`. A row whose operation is not `RUNNING` shows "Trip paused" and **Resume to accept** instead of Accept. |
| `impact` | **`PENDING` rows only**, `null` otherwise, and `null` when no day remains: what accepting does to that day. See below. Also `null` when the route cannot be measured. |
| `fit` | D-13: `{level, pickupIsYourStop, stopLabel, addedMinutes, arrivesOnTime, projectedArrivalLocal, lateMinutes, leg, dropoffLabel, stillLeaveAtLocal}`. `level` is `fits` (her pickup is one of his stops and her drop-off his stop or destination: 0 minutes, green) or `costs` (amber, with `addedMinutes`; `arrivesOnTime: false` and `lateMinutes` when she'd make him late). A way-back request has `leg: return`, `dropoffLabel` and `stillLeaveAtLocal` (`HH:MM`). 🔴 **When `impact` is `null`** (a decided row, or a route that cannot be measured), `arrivesOnTime`, `lateMinutes` and `projectedArrivalLocal` are `null`, and so is `addedMinutes` on `costs` (it stays `0` on `fits`): hide those figures, never read `null` as 0 minutes or on time. |
| `rider` | `{firstName, rating, rides, onTimeRate, photoUrl, verified}` (`photoUrl` is `null` until passenger photos, step 5). `verified` is `true` once her government ID is approved (the tick after her name). |
| `days[]` | `{date, state}`: `seat` · `last_seat` · `full`, for the one-ride date or the next date of each requested weekday. |
| `suggestedStop` | `{stopId, label, walkMinutes, addedMinutes}` or `null`: the one-tap **Suggest {stop}** (D-13). Only his own stops; her walk ≤ `commute.suggest_max_walk_minutes` (10, walking directions); never a stop after her drop-off; sorted by minutes added for him, then her walk. Computed when she asks and stored. `null` when she already asked at his stop → the button reads "Suggest a pickup". |
| `answerBy` · `requestGroupId` · `returnLeg` | As on her side. A both-ways request is one card: answer it with the group calls. |

**`?status=`**: a comma-separated list, any case, as on `GET /seat-requests`, e.g.
`?status=PENDING,COUNTEROFFERED`. Paging and `meta.total` describe the filtered list. An unknown status
→ `422 VALIDATION_FAILED`. Left out: every status. Answered statuses (`APPROVED`, `REJECTED`, `EXPIRED`,
`COUNTEROFFERED`) only within `booking.answered_list_days` (30) (D-19: the Answered tab is
`?status=APPROVED,REJECTED,EXPIRED,COUNTEROFFERED`).

**`?sort=best`** (D-13): best fit first, then the earliest `answerBy`. Default is newest first.

**`meta.counts`** `{needsYou, waitingList, answered}`: the three tab counts (D-19). **`meta.autoBookSuggestion`**
`{commuteId, examples[]}` (first names) once he has accepted `booking.auto_book_offer_after` (2) fitting requests on a
trip and hasn't answered `PATCH /commutes/{commute}/auto-book` yet; otherwise `null` (D-17).

`seat_requested` carries **`data.fits`** (`1`/`0`, D-12). When it fits the push actions are Accept (`/approve`,
with `Idempotency-Key`) · Decline (opens the app on the reason chips; never `/reject` from the push) · Open; when it
costs minutes, only Open. `pendingRequests.count` on `/driver/home` counts
`PENDING` only, both kinds, so it equals `meta.total` of `?status=PENDING`.

| `impact` field | Meaning |
|---|---|
| `tripId` · `tripDate` | The day the numbers are for. |
| `addedMinutes` | How much longer that day's run gets, measured against the confirmed stops. |
| `addedMetres` | Item 47 (2026-11-24): how much longer that day's run gets in distance with her on board, by the same stops and settings ("+1.2 km"). Never negative. |
| `maxDetourMinutes` · `withinLimit` | The outer whole-trip limit (COM-40). Use `withinLimit`, don't compare the numbers. |
| `tier` · `extraMinutes` | `on_way` shows "On your way". `far` shows "A bit far · you'd leave about {extraMinutes} min earlier". `null` is beyond both. The same two fields are on `counteroffer-options`, `pickup-preview` and search results. |
| `promisedArrivalLocal` · `projectedArrivalLocal` | The promised arrival, `null` on a day with no promise, and when the run would arrive with her on board. |
| `canAccept` | `false` when `/approve` would answer `409 BOOKING_BREAKS_FROZEN_PROMISE` or `409 BOOKING_MOVES_FROZEN_PICKUP` today (`blockReason`: `promised_arrival` or `frozen_pickup`). Disable Accept and offer Counteroffer and Reject (BOOK-15). Always `true` on a `waitlist_application`. |
| `blockReason` | `promised_arrival` when `canAccept` is `false`, otherwise `null`. |

⚠️ `canAccept` is a read, not a reservation. Keep handling the `409`, because the run can change between
the read and the tap.

🔴 **Every request has an answer deadline** (P-14, BC-1; replaces R-4). `answerBy` (UTC) and `answerByLocal`
(Cairo, `YYYY-MM-DD HH:MM:SS`) are on every open request:

- **Normal:** the earlier of 24 h after it was sent and **8:00 PM the evening before** the first ride day.
- **Sent after that 8:00 PM:** the earlier of 2 h after it was sent and her pickup.
- **After her pickup time:** refused, `422 REQUEST_TOO_LATE` (`error.fields.pickupAt`). After the trip's departure:
  `422 BOOKING_DEADLINE_PASSED`. So she can ask right up to the trip's departure (since 2026-12-02; it was 30 min before her pickup).
- The first ride day is the one-ride date, or for a weekly request the first requested weekday whose pickup is still
  ahead. "Pickup" is her pickup time that day. Cairo time, DST-aware. All the numbers are settings
  (`booking.answer_deadline_hours` 24, `booking.answer_deadline_evening_hour` 20,
  `booking.late_request_window_minutes` 120, `booking.late_request_cutoff_minutes` 0).
- A suggested pickup (`COUNTEROFFERED`) moves the clock to her: `answerBy` is recomputed from that moment.
- A place on the waiting list (`WAITLISTED`) never expires: `answerBy` is `null`.
- At `answerBy` with no answer, `requests:expire` (every minute) moves it to **`EXPIRED`** with `endedAt`, and she
  gets `seat_request_expired` with `data.alternativesCount` and `data.alternativesAroundLocal` (other rides that day
  within an hour, "2 other rides leave around 7:25 AM"). Both legs of a `requestGroupId` end together.
- A late approve answers `409 SEAT_REQUEST_NOT_PENDING` (`error.fields.expiredAt`).
- A request on a car **already moving** keeps its three minutes (`answerBy` three minutes out).

Show "5 h left" from `answerBy`.

#### `GET /driver/seat-requests/{seatRequest}` — active, profile complete

Item 44 (2026-11-24): one request on the caller's own commute, the **same row** as `GET /driver/seat-requests`
(with `commuteStatus`, `commuteIntake`, `commuteOperation`, `commuteOperationReason`, `hasOtherConfirmedCommute` and, while `PENDING`, `impact`). Use it
for a notification that opens one request. `404` for anybody else's.

#### `POST /driver/seat-requests/{seatRequest}/approve` — active, profile complete

One call handles both a trial and a recurring membership.

🔴 **A paused or stopped trip answers `409 COMMUTE_PAUSED`** (2026-11-24), and one whose `intake` is not `OPEN` answers `409 COMMUTE_NOT_TAKING_REQUESTS` (BC-11), on `/approve`, `/waitlist` and
`/counteroffer`: "This commute is paused. Resume it to accept requests." Before, `/approve` answered
`SEAT_UNAVAILABLE`, which read as "this seat was taken".

| Field | Meaning |
|---|---|
| `seatRequest` | The request, now `APPROVED`. |
| `membership` | The group member row created or upgraded. |
| `bookings[]` | **A trial produces one; a recurring membership produces one per committed day.** Do not assume a single booking. |
| `seatedDays` | How many days were successfully booked. |
| `skippedDays` | `[{date, tripDate, reason, code, waitlisted}]`: days that could not be booked. A `full` day also puts her on that weekday's waiting list (`waitlisted: true`, D-15). `reason` is `full` · `breaks_arrival` · `unavailable`; `code` is the exact refusal. `unavailable` is **not** the 12-hour lock: it is `BOOKING_ALREADY_BOOKED` (she already holds a seat on that run, or rides another commute at the same time, e.g. her trial day) or `BOOKING_DEADLINE_PASSED` (the run has left). **Show these** — a member who thinks they have five days and has four will find out on the wrong morning. |

| `firstRide` | `{date, pickupLocal, stopLabel, seatsTaken, seatsTotal, keepPiastres}`: the hello sheet (D-15), "Tuesday 20 Oct · 3 of 3 seats · You keep EGP 68 a ride". `null` with no booking. |
| `bookedInstantly` | `true` when the request booked at once (P-12). |
| `requestGroupId` · `otherLegs[]` | For a both-ways request: the other leg as `{seatRequest, bookings[], skippedDays[], waitlisted}`. `waitlisted: true` means its day was full and that leg went on the waiting list. |

**Undo (D-15).** The answer carries **`meta.undo: {token, until}`** (1.13). Until `until` she is told nothing;
`POST /undo/{token}` removes the bookings, gives the seats back and puts the request back to `PENDING`.

A leg of a both-ways request can't be approved alone: **`409 SEAT_REQUEST_GROUPED`** (`error.fields.requestGroupId`);
use the group call below.

Refusals to handle: `SEAT_UNAVAILABLE` (the day filled — reload, and a trial row now reads `kind: waitlist_application`),
`SEAT_REQUEST_NOT_PENDING`, **`BOOKING_ALREADY_BOOKED`** (409 — she already holds a seat at an
overlapping time; `error.fields.overlapsBookingId` is hers and is **not** shown to the driver, so
just say she is no longer free then), `BOOKING_DEADLINE_PASSED` (the day has left),
`BOOKING_BREAKS_FROZEN_PROMISE`, `BOOKING_MOVES_FROZEN_PICKUP`, `DRIVER_COMMISSION_OVERDUE`.

#### `POST /driver/seat-requests/{seatRequest}/reject` — active, profile complete

**Request:** **`reasonCode`** (required, P-17/D-14): `car_full` · `pickup_off_road` · `different_time` · `other`, and
`note` (optional, max 200). The passenger sees both as `declineReason`, plus `alternatives`. A decline never
counts against the driver. **Answers** the request, plus **`meta.undo: {token, until}`** (1.13): the
passenger is told nothing until `until`, and `POST /undo/{token}` before then puts the request back as it
was (`PENDING`, or `WAITLISTED` with its place). A both-ways request is declined whole (both legs).
`seat_declined` carries `data.reasonCode`, `data.alternativesCount` and `data.alternativesAroundLocal`.

#### `POST /driver/seat-request-groups/{group}/approve` — active, profile complete

**Accept both** (P-10, D-13): approves both legs of `requestGroupId` in one transaction. Same answer as
`/approve` (`201`, `meta.undo`), with the way back in `otherLegs[]`. A way back whose days are all full goes on
the waiting list (`otherLegs[0].waitlisted: true`). One `seat_approved` for both. Takes `Idempotency-Key`.

#### `POST /driver/seat-request-groups/{group}/reject` — active, profile complete

**Decline** both legs: the same body and answer as `/reject` (`reasonCode`, `note`, `meta.undo`).

#### `POST /driver/seat-requests/{seatRequest}/waitlist` — active, profile complete

Puts her on the waiting list of **every weekday she asked for** (a one-ride request: the weekday of her day;
weekly: the weekdays of `requestedDaysMask`), in the order riders joined. **This is the approve call for a
`waitlist_application`** (BOOK-18): the driver accepting her onto his list. The place never expires
(`expiresAt: null`). `waitingWeekdays` on the answer lists the weekdays.

**`409 BOOKING_WAITLIST_FULL`** once **10** people are already waiting on that commute. The 10 is an
**admin setting** (`booking.max_waitlist_size`, Settings → Booking and waiting list), so never
hard-code it — show the refusal as "Your waiting list is full" and let him decline instead.

🔴 **This changed, and your screen 20 was right all along.** It used to promote **one** person into
the driver's inbox as a fresh decision. Now, when a seat frees, it is **offered to everybody
eligible at once** and the **first acceptance wins** — because everybody on the list is already
driver-approved: she approved them when she waitlisted them. So there is no second decision to wait
for, and "waitlist fills empty seats automatically" is now accurate.

⚠️ **There is no position** (P-19): the passenger never sees one, and the driver's list shows riders in the
order they joined. There is no waiting-list cap unless staff set `booking.max_waitlist_size` (0 = no cap); keep
handling `BOOKING_WAITLIST_FULL`.

#### The 12-hour schedule lock

🔴 **A day stops changing 12 hours before it departs** (Feature 03 v5). Two things follow, and both
can refuse a call you already built.

| | |
|---|---|
| **`POST /driver/pickup-requests/{pickupRequest}/approve`** and **`/pickup-requests/{pickupRequest}/accept-alternative`** | Answer **`409 COMMUTE_SCHEDULE_LOCKED`** when any affected day is inside the window. `error.fields` carries `lockedFrom` and `lockHours`. Tomorrow morning's meeting point stops moving 12h before she stands on it. |
| **Approving or accepting a seat** | Answers **`409 BOOKING_BREAKS_FROZEN_PROMISE`** when the new rider's two points would land the run past the arrival the passengers already on board were promised. `error.fields` carries `promisedArrivalAt`, `projectedArrivalAt` and `lockedFrom`. |
| **Approving or accepting a seat** | Also answers **`409 BOOKING_MOVES_FROZEN_PICKUP`** when the new rider would move a passenger already on board to a pickup time more than 5 minutes from hers. `error.fields` carries `maxShiftMinutes`, `allowedShiftMinutes` and `lockedFrom`. |

> ⚠️ **What the lock does NOT change, because it was already stricter.** A published commute's route
> and schedule cannot be edited at all — `PUT /commutes/{commute}/route` and `/schedule` answer
> `409 COMMUTE_NOT_EDITABLE` on anything that is not a draft, and always have. People book specific
> days on the strength of both. So there is no "12 hours before" for those: they are frozen from
> publish.
>
> A locked day **nobody has booked** is not locked for these purposes. The lock protects the people
> who planned around the day, so a driver editing her own empty morning is not stopped.
>
> A day with **no `promisedArrivalTime`** is judged on capacity and detour alone — no promise, no
> breach. Nothing is refused against null.

**The way a published commute DOES change** is the change-proposal flow below, which exists for
exactly this: every affected passenger has to say yes.

#### Change proposals — change days or times from a start date (P-31, D-29, BC-3)

🔴 `PUT /commutes/{commute}/route` and `/schedule` still answer `409 COMMUTE_NOT_EDITABLE` on a published
trip. To move its days, arrival time, way-back leave time or stops, the driver sends a **change proposal**.
It **starts on its date** (`effectiveFrom`, at least `commute.change_notice_days` = 7 days ahead) and covers
the whole trip: both directions when a way back is linked. Each affected rider decides for herself:
**Keep riding** or **Leave for free**. Nobody can block it, and silence counts as leaving.

| Rule | What it means for your screens |
|---|---|
| **Who is asked** | A rider is affected when she has a confirmed seat from `effectiveFrom` on a direction whose time or stops change, or on a weekday the new `daysMask` drops. Riders on an untouched direction are not asked (`unaffectedLegs`). Someone who books after it was sent is asked by the next sweep. |
| **Her deadline** | `answerBy`: 8 PM Cairo on **her own** last ride before `effectiveFrom` (any of her weekdays, either direction), or 8 PM the evening before `effectiveFrom` if she has none. She can change her answer until then. A reminder (`time_change_reminder`) goes 24 h before (`commute.change_reminder_hours`). |
| **No answer** | At `answerBy` she is set to `leave` and gets `time_change_left`. |
| **On `effectiveFrom`** (00:00 Cairo) | The trip's weekday template and every drive from that date get the new days, times and stops. A dropped weekday's drives are cancelled (`cancelledReason: schedule_changed`, no fee for anyone). Leavers' seats from that date are cancelled with **no fee, no warning and nothing on either record** (`cancelledReason: time_change_left`), on both directions; their membership ends after their last ride, and the freed weekdays are offered as weekly seats to everyone waiting (P-19). Keepers and the driver get `time_change_applied`. |
| **Waiting list** | **Kept.** Everyone waiting gets `waitlist_terms_changed`; later seat offers show the new times. Only a dropped weekday's waiting entries go. |
| **One at a time** | One `PENDING` proposal per trip (either direction): `409 CHANGE_PROPOSAL_ALREADY_OPEN`. To change it, withdraw it (`DELETE`) and send a new one. There is no revise and no `version`. |

Statuses: `PENDING` → `APPLIED`, or `WITHDRAWN`.

**`GET /driver/commutes/{commute}/change-proposals/preview`** — the same fields as the send, as query parameters.
Nothing is saved. → `{ affected[] { firstName, leg, weekdays[], previousPickupLocal, newPickupLocal, answerBy, answerByLocal }, unaffectedLegs[], answerBy, answerByLocal, effectiveFrom }` — one row per rider per direction ("Way back riders aren't affected · Send to 3 riders"); the top `answerBy` is the latest of the riders'. `newPickupLocal` is `null` on a weekday the change drops. First names only.

**`POST /driver/commutes/{commute}/change-proposals`** — **Request:** `effectiveFrom` (`YYYY-MM-DD`), optional
`note` (≤ 500), and at least one of `daysMask` (1–127, both directions), `arriveByLocal` (`HH:MM`, the **going**
direction's arrival), `leaveAtLocal` (`HH:MM`, the **way back**'s leave time), `pickupPoints[]` (`{lat, lng, address}`,
the stops of the trip in the URL). → `201`, the driver's shape below.

| Refusal | When |
|---|---|
| `422 CHANGE_TOO_SOON` | `effectiveFrom` is under 7 days away: `fields.earliestEffectiveFrom`. |
| `409 CHANGE_PROPOSAL_ALREADY_OPEN` | One is already `PENDING` on this trip. |
| `422 COMMUTE_ROUTE_INVALID` | A stop is too far from the route: `fields["pickups.{index}"]`. |
| `409 COMMUTE_SCHEDULE_OVERLAP` | The new times clash with another of his trips. |
| `409 COMMUTE_NOT_EDITABLE` | The trip isn't active. |
| `422` | Nothing changes, `arriveByLocal` with no going direction, `leaveAtLocal` with no way back, or `daysMask` on a one-time trip. |

The proposal: `id`, `commuteId`, `linkedCommuteId`, `direction`, `status`, `effectiveFrom`, `note`,
`changes` and `previous` (each `{daysMask, weekdays[], arriveByLocal, leaveAtLocal, pickupPoints[]}`, `null` when not
part of it), `appliedAt`, `withdrawnAt`, `createdAt`.

**`GET /driver/change-proposals`** — his proposals (paginated, optional `?commuteId=`, either direction). Adds
`affectedCount`, `keepCount`, `leaveCount`, `waitingCount` and `riders[] { firstName, legs[], weekdays[], response:
keep|waiting|leave, respondedAt, answerBy, lastRideDate }` (D5.4b "Agreed · Thu 22 Oct"). `lastRideDate` is set for
leavers only. 🔒 First names only; never a phone, a gender or a full name.

**`DELETE /driver/change-proposals/{proposal}`** — withdraw. `409 CHANGE_PROPOSAL_NOT_LIVE` once it isn't `PENDING`.

**`GET /change-proposals`** — the `PENDING` proposals she is asked about. **`GET /change-proposals/{proposal}`** — one,
whatever its status, for a rider who was asked; `404` for anyone else. Her shape adds `card` (A-01), `driver
{firstName}`, `response` (`keep` · `leave` · `null`), `respondedAt`, `answerBy`, `answerByLocal`, `legs[]`, `weekdays[]`,
`lastRideIfLeaving` (her last ride before the change), `myPickup {label, previousPickupLocal, newPickupLocal}` (`label`
her pickup place; the times are her first ride from `effectiveFrom`, `Y-m-d H:i:s`; `null` once applied), `pricePiastres`
(her seat price on this trip, `null` when she has no booking on it), `previousArrivalLocal` / `newArrivalLocal` (going) and
`previousLeaveLocal` / `newLeaveLocal` (way back), `H:i:s`.

**`POST /change-proposals/{proposal}/respond`** — **Request:** `response` of `keep` · `leave` (A-03 `Idempotency-Key`;
the push's Keep riding · Leave for free buttons call it). Changeable until `answerBy`; after it, or once applied,
`409 CHANGE_PROPOSAL_NOT_LIVE` (`fields.status`, `fields.answerBy`). The driver gets `time_change_answered`.

> 🔒 **A rider never sees how the others answered** — no roster or counts on her view.

#### `GET /driver/seat-requests/{seatRequest}/counteroffer-options` — active, profile complete

The Counteroffer screen in one read: each of the commute's advertised stops, costed for this passenger
as a pair with her other point. `409 SEAT_REQUEST_NOT_PENDING` once the request is answered, `404` for
anybody else's request.

| Field | Meaning |
|---|---|
| `tripDate` · `departureLocal` | The day in view, as on the inbox row. |
| `maxDetourMinutes` | RAFEEQ's whole-trip cap. |
| `canDropPin` | `true`: the driver can also place his own pin (C04), and send it as `{lat, lng, label}`. |
| `requested` | `{pickup, dropoff, addedMinutes, withinLimit, tier, extraMinutes}`: what she asked for. |
| `route` | `{polyline, distanceMeters, durationSeconds}`: the published route. `polyline` as on `GET /commutes/{commute}`: the road, or `null` (then draw it from Google). |
| `pickups[]` · `dropoffs[]` | The options: `{suggestionId, label, lat, lng, addedMinutes, changeFromRequestedMinutes, walkMeters, withinLimit, tier, extraMinutes, refusalCode}`. Her own suggested point is left out. |

`changeFromRequestedMinutes` is negative when the option saves time ("saves 6 min"). `walkMeters` is the
straight-line distance from the point she asked for, so show it as approximate. `refusalCode` is the code
`/counteroffer` would answer for this option, or `null`: disable the option when it is set. Send the
choice as `{suggestionId}`. The driver's own start and end are never options.

#### `POST /driver/seat-requests/{seatRequest}/counteroffer` — active, profile complete

🔴 **The driver's third answer: "I can take you, from somewhere else."** Feature 03 v5 §2 makes
Accept / Reject / **Counteroffer** her three explicit choices.

**Request:** `pickup` and/or `dropoff` — **at least one**, each in the same two forms as a seat
request (`{suggestionId}` or `{lat, lng, label}`) — plus an optional `note` (max 255) she will read
before deciding, and **`allowKeep`** (optional, default `false`, D-16): "Let her keep Gate 6 if she wants". With
it on, her **Keep** books her at her own pickup at once.

**Undo (D-16).** The answer carries `meta.undo`; `pickup_suggested` waits for the window. On a both-ways request
the suggestion applies to the **going** leg (send either leg's id) and moves both legs to `COUNTEROFFERED`; one
`pickup_suggested` (BC-10) with `data.requestGroupId` and `data.allowKeep`.

```
POST /driver/seat-requests/{seatRequest}/counteroffer
{ "pickup": { "lat": 30.0630, "lng": 31.3300, "label": "Petrol station, not the side street" },
  "note": "I can't get into that street at 7am." }
```

| | |
|---|---|
| **Nothing is committed** | The request becomes `COUNTEROFFERED`. The agreed points do **not** move, no booking is created, and no seat is taken. Only the end she actually moved is recorded — counter the drop-off and `counteroffer.pickup` stays null, so the passenger is shown one decision instead of being asked to re-agree to her own choice. |
| **It is still her one open request** | She cannot file another on this commute while the conversation is live. |
| **Her clock** | `answerBy` is recomputed from the moment he suggests (P-14). At it the request is `EXPIRED`. |
| **Pending only** | A waitlisted request answers `409 SEAT_REQUEST_NOT_PENDING`: she is on a list because there was no seat, and countering her meeting point would answer a question nobody asked. |

The proposed pair is judged by the same rules as a passenger's own — `SEAT_REQUEST_POINTS_SAME`,
`SEAT_REQUEST_POINTS_OUT_OF_ORDER`, `SEAT_REQUEST_SUGGESTION_UNKNOWN`, `PICKUP_DETOUR_TOO_LONG`. A
driver can propose something unworkable too, and the check protects the riders she has already
promised. A body that moves nothing — no points, or her echoing the passenger's own coordinates back
— answers `422`.

#### `POST /seat-requests/{seatRequest}/counteroffer/accept` — active, profile complete

The passenger agreeing. **This confirms the seat** and returns the approval (same shape as
`/approve`, `201`): the driver proposed the place, so she has already said yes on those terms.

> 🔴 **It can still fail with `409 SEAT_UNAVAILABLE`.** Her counteroffer promised a **meeting
> place**, never that a seat would still be free — somebody else can take the last one while the
> conversation is open. Her request survives in that case, so she is not burned.
>
> The agreed point comes back with `source: driver_counteroffer`, not `custom_map`. A dispute about
> somebody waiting at the wrong corner turns on whose idea the corner was.

The driver is told with **`seat_counteroffer_answered`** (`data.choice: accepted`, `data.stopLabel`).

#### `POST /seat-requests/{seatRequest}/counteroffer/keep` — active, profile complete

**Keep her own pickup** (P-18, D-16), only when `counteroffer.allowKeep` is `true`: books her at the pickup she
asked for, in the seat transaction, with the same refusals as accept. `409 KEEP_NOT_ALLOWED` when the
suggestion has `allowKeep: false`. The answer is the approval shape (`201`), with the arrival her pickup gives in
`firstRide.pickupLocal`. The driver gets `seat_counteroffer_answered` with `data.choice: kept`. Takes
`Idempotency-Key`. Both legs of a both-ways request are booked.

#### `POST /seat-requests/{seatRequest}/counteroffer/decline` — active, profile complete

The passenger refusing (both legs of a both-ways request). The driver gets `seat_counteroffer_answered` with
`data.choice: declined`. The request closes as **`COUNTEROFFER_DECLINED`** — its own status, not
`REJECTED` (which would read as the driver refusing her) and not `WITHDRAWN` (which would read as
backing out before an answer). Both of those histories are read by somebody deciding whether to
accept the other person later.

It does **not** return to `PENDING`: the driver would see the same two points she had just declined
and the pair would loop.

> 🔒 **Chat is not consent.** v5 says so in terms, and it is why this is three endpoints rather than
> a message thread. Two people can agree a corner in chat in ten seconds and nothing in the system
> would know — the driver's route would still point at the original, the attendance geofence would
> still measure against it, and a dispute would be settled against a record that disagreed with both
> of them. Never treat a chat message as the agreement.

#### `GET /seat-offers` — active, profile complete, paginated

Seats she has been offered while waiting. Open ones first, then history. **`?status=OPEN`**, or any
comma-separated list for the history (`?status=ACCEPTED,DECLINED,TAKEN_BY_OTHER,CLOSED`), TRIPS-14;
paged with `perPage`, and an unknown status → `422`.

| Field | Means |
|---|---|
| `status` | `OPEN` · `ACCEPTED` · `TAKEN_BY_OTHER` · `DECLINED` · `INELIGIBLE` · `CLOSED` · `WITHDRAWN` |
| `tripId` · `seatRequestId` | Which day, and which waiting request it came from. |
| `trip` | `date`, `departureAt`, `departureLocal`, `pricePiastres` — so the list reads without a second call. A seat on Wednesday is a different decision from a seat tomorrow. |
| `offeredAt` · `closedAt` | |
| `originLabel` · `destinationLabel` | The commute's two ends (TRIPS-13). |
| `driver` | The driver as a `person`: `publicFirstName`, rating, badges. 🔒 Never a full name, phone, user id or plate. |
| `vehicle` | `make`, `model`, `colour`. No plate. |
| `pickup.label` · `dropoff.label` | The points on her waiting request. |
| `promisedArrivalLocal` | The arrival the driver promised that day (`HH:MM`), or `null`. |
| `conflictingBookingId` | Her own booking that overlaps this seat in time (R-3), the one **Switch Commute** replaces, or `null`. Only on an `OPEN` offer. |
| `conflictingSeatRequestId` | Her own **pending** seat request on another commute that overlaps this seat in time, or `null`. Read its driver and date with `GET /seat-requests/{seatRequest}`. Accepting this seat turns that request into a request to join that driver's waiting list (`kind: "waitlist_application"`, still `PENDING`); the driver then decides. Only on an `OPEN` offer. |
| `pickup.estimatedLocal` | `HH:MM`, when the car should pass her pickup that day, along the published route. `null` when the route can't be read. |
| `dropoff.estimatedLocal` | `HH:MM`, the promised arrival (`promisedArrivalLocal` as a clock). |
| `source` | `seat_freed` (a seat came free, everybody waiting was offered it) · `driver_resume` (the driver chose her on resume, COM-33). A swap's head start is a `seat_freed` offer with `firstToTake: false`. |
| `isPreviousPassenger` | She has held a seat on this commute before. "Previous passenger". |
| `commitment` | `one_ride` · `every_week`, from her waiting request. |
| `offerGroupId` | The release this row belongs to: every row of one offer to her shares it (a weekly offer, a resume). Draw rows with the same id as one card and take them with the group calls. |
| `daysMask` | On `every_weekday` and `driver_resume` rows: the weekdays of that group, same bits as `requestedDaysMask` (Sat 1, Sun 2, Mon 4, Tue 8, Wed 16, Thu 32, Fri 64). `null` otherwise. |
| `scope` | `one_date` (a seat on this one date, P4.4) · `every_weekday` (this weekday every week from `fromDate`, P4.4c "Thursdays are now part of your weekly seat"). |
| `weekday` · `fromDate` | On `every_weekday`: the weekday (`sat` … `fri`) and the first date. `null` on `one_date`. |
| `firstToTake` | `true` when everyone on the waiting list was offered it and the first to take it wins (P4.4b). `false` during a swap's head start: she alone has it for now. |
| `headStartUntil` | While `firstToTake` is `false`: when it goes to everyone (after `booking.swap_offer_wait_minutes`, 60, or `booking.swap_offer_widen_hours_before`, 12 h, before the ride, whichever is first). `null` otherwise. |
| `card` | The A-01 card (1.12): `NEEDS_YOU` + `seat_offered` / `seat_back_offered` while `OPEN`. |
| `closedReason` | `null` while `OPEN` or `ACCEPTED`. Else `car_passed` · `already_booked` · `seat_taken` · `declined` · `withdrawn_by_driver` · `request_withdrawn` · `day_cancelled` · `commute_paused` · `commute_deleted` · `vehicle_replaced`. |
| `passedPointLabel` | Only with `car_passed`: her pickup label, for "{name}'s trip is already past **Rehab Gate 2**". `null` otherwise. |
| `stillWaiting` | She is still on a weekday's waiting list with that request (`waitingWeekdays` not empty), so "You're still on the waiting list for future dates" is true. |

**A freed seat is offered to everyone eligible on that day's waiting list at once, and the first to take it
wins** (P-19). There is no position, no batch and no timer. A **weekly** offer (`every_weekday`) is **one row
per date** of that weekday, sharing `offerGroupId`; accepting any one of them (or the group) takes **every** open
date of that weekday, books her on every future one (the weekday joins her weekly seat) and takes her off that
weekday's waiting list. A `one_date` seat taken by a weekly rider books that date only, and she stays on the list.
Each date is won or lost on its own. **A swap's chosen rider gets it alone first** (`firstToTake: false`,
`headStartUntil`); it goes to everyone when she declines, after 60 min with no answer, or 12 h before the ride.
Offers from a resume are also one row per day.

🔴 **`TAKEN_BY_OTHER` and `CLOSED` are different and the wording matters.** The first means somebody
was quicker; the second that the seat stopped existing (the day was cancelled, or the driver filled
it herself). Show them differently — otherwise somebody believes she keeps losing races she never
ran.

> 🔒 There is **no** field here for her position, how many others were offered it, or who they are.
> A waiting list is a set of people who all want the same commute, and telling each of them who they
> are racing would turn a seat into a social problem.

#### `GET /seat-offers/{offer}` — active, profile complete

One offer, exactly as a row of `GET /seat-offers`, **in any status** — so a push opened late shows
"Somebody was quicker" or "No longer available" and not an error. `404` for somebody else's.

#### `POST /seat-offers/groups/{group}/accept` — active, profile complete

`{group}` is an `offerGroupId`. Accepts every **open** day of that offer (weekly or resume), one day at a time,
earliest first, each by the ordinary accept rules (first to accept wins that day). Answers the
bookings it made, plus `meta.offers[]` with one row per day: `{offerId, status, bookingId, error}` —
`status` `ACCEPTED`, or the offer's status when that day was lost or already ended, with the error
code that lost it (`SEAT_OFFER_CLOSED`, `BOOKING_ALREADY_BOOKED`, …). Some days can be lost while
others are won; show which. `409 SEAT_OFFER_CLOSED` (with `fields.offers`) when **no** day could be
taken. `403 RIDING_SUSPENDED_FOR_DEBT` stops the whole call. `404` for a group that isn't hers.

#### `POST /seat-offers/groups/{group}/decline` — active, profile complete

Declines every open day of the group. Answers all the group's rows. She stays on the waiting list.

#### `POST /seat-offers/{offer}/accept` — active, profile complete

Takes the seat. Returns the **booking** on success — no further driver approval.

**First acceptance wins, decided by server transaction order.** Not by whose tap was first: who
reaches us first depends on her signal and her distance from our servers, which is not a fair basis
for giving away a seat.

If she was slower: **`409 SEAT_OFFER_CLOSED`**, with `error.fields.status` saying which
(`taken_by_other`, `closed`, `ineligible`). **Show "somebody was quicker", never "something went
wrong"** — it is a state refusal, not a fault of hers.

Somebody else's offer answers **`404`**, not `403`. A `403` would confirm the id exists.

**Switching a seat — the same call, three optional fields.** This is how a passenger moves from one
commute to another without ever holding two seats or losing both.

```
POST /seat-offers/{offer}/accept
{ switchFromBookingId: "...", switchReason: "voluntary" | "driver_delay",
  switchScope: "this_date" | "all_future_weekdays", joinOldWaitlist: true }
```

| Field | Means |
|---|---|
| `switchFromBookingId` | The confirmed booking she is giving up. **One transaction**, so there is no instant where both are confirmed and no way to end up with neither. Omit for a plain acceptance. |
| `switchReason` | `voluntary` applies the **normal cancellation policy** to the seat she leaves. `driver_delay` carries **no cancellation fee** and records the old booking as cancelled **by the driver** — so a driver running late does not land on the passenger's record. |
| `switchScope` | `this_date` (**the default**) or `all_future_weekdays`. See below — this one needs a warning screen. |
| `joinOldWaitlist` | `true` rejoins the old driver's waiting list. **She does not approve it again** — the passenger already held a seat in that car. It **reserves nothing**: she waits for an offer like anybody else, and the seat may go to somebody quicker. **Scoped to match**: for `this_date` she rejoins for that one morning; for `all_future_weekdays` for the whole pattern. |

> 🔴 **It never leaves two overlapping confirmed bookings** — if she already holds a confirmed seat
> on the target day, the call answers `409 BOOKING_ALREADY_BOOKED` and nothing moves.
>
> 🔒 The booking in `switchFromBookingId` must be **hers**. Somebody else's answers `404`.

##### `switchScope: "all_future_weekdays"` — warn before you send it

🔴 **She gives up every future morning she still holds on the old commute, and gets ONE in
return** — the day this offer is for. Nothing replaces the rest and nothing gives them back: each
released seat goes straight to whoever is waiting on that day. An offer is for one occurrence, so no
implementation could honestly cover a month, and v5 §231 says outright that replacement capacity is
**not guaranteed** on days she has not confirmed.

So v5 also says the UI must warn clearly, and the response tells you what it cost:

```
meta: { releasedDates: ["2026-11-02", "2026-11-03", "2026-11-04"] }
```

**Read `meta.releasedDates` and show them.** It is `[]` for a plain acceptance and for a
`this_date` switch. She should not have to compare two screens to find out which mornings she lost.

| | |
|---|---|
| What is released | Every **future** confirmed booking of hers on the old commute. A morning already over, under way or finished is never touched. |
| Whose | Hers only. Another passenger's recurring days on the same commute are untouched. |
| The fee | Per the `switchReason`, applied the same way to every released morning — so `driver_delay` charges **nothing on any of them**, rather than turning one driver's lateness into four fees. |
| `this_date` | The default on purpose: it is the recoverable choice, and a client that forgets the field must not end somebody's term. |

⚠️ **Not built: the mixed case.** v5 lists *"recurring switch for dates with mixed availability"*
among the things it has not specified — choosing a subset of future weekdays, or replacing some days
and not others. This scope is all of them or none, and a per-weekday selector would be a guess at an
unwritten rule.

**Also not built:** a standalone switch endpoint on the booking itself (v3 proposes one; this is the
offer path instead).

#### `POST /seat-offers/{offer}/decline` — active, profile complete

She turns this seat down. Returns the offer with `status: DECLINED`.

🔴 **This offer only. She stays on the waiting list** — her place, her position and the driver's
approval of her are all untouched, and the next seat that frees is offered to her like anybody
else's. Build the screen so it says that: a woman who thinks declining costs her her place will sit
on an offer she cannot use rather than release it.

`DECLINED` is its own status and not `CLOSED`, because it is the one ending that was her decision.
In her history, "I turned down that Tuesday" should not read like "that Tuesday fell through".

Declining an offer that has already ended answers **`409 SEAT_OFFER_CLOSED`** with
`error.fields.status` — usually `taken_by_other`, meaning somebody accepted while she was looking at
it. Show that, not a failed tap. Somebody else's offer answers **`404`**.

> 🔒 The driver is never told who declined, only who accepted. She does not owe anybody an
> explanation for one Tuesday.

#### `PATCH /seat-requests/{seatRequest}/availability` — active, profile complete

"I can't ride today" on a waiting-list membership. Body: `{ "available": true | false }`.

⚠️ **v5 proposes this as a PATCH on `/waiting-list-memberships/{id}/availability`.** There is no such
resource: a waiting-list membership **is** a seat request the driver answered with `Waitlist`, and
the id you already hold is that request's. One row, one path.

| | |
|---|---|
| `available: false` | You are not offered **today's** seats on this commute. |
| `available: true` | Back in. |
| Read it from | `availableToday` on any seat request (`GET /seat-requests`, and the response here). |

🔴 **It only ever affects today, and it clears itself.** A recurring membership keeps every other
day it is waiting for, and tomorrow `availableToday` is `true` again without you sending anything —
the server stores the day she meant, not a flag somebody has to remember to turn off. Do not cache
it across midnight.

**There is no date field and there will not be one.** The server decides which day "today" is, in
the commute's own timezone. A phone with the wrong clock or the wrong timezone would otherwise
exclude her from a morning she fully intended to ride.

| It does not | |
|---|---|
| cost her anything | No penalty, no reliability effect, no record of how often she changed her mind. Say so on the screen. |
| end her membership | Position, approval and future days are untouched. |
| restore closed offers | Coming back does not reopen offers that closed while she was out — those seats belong to somebody else now. |

A request that is not on a waiting list answers **`409 SEAT_REQUEST_NOT_WAITLISTED`** with the
current status in `error.fields.status`. Somebody else's answers **`404`**.

#### `GET /driver/seat-offers` — active, profile complete

One item per seat round on an upcoming day, soonest first. Not paginated. An item leaves this list when
its day leaves. **`?status=`**: comma-separated `OPEN`, `ACCEPTED`, `CLOSED`, any case.

| Field | Meaning |
|---|---|
| `releaseEventId` | The round. A second seat on the same day is a second item. |
| `tripId` · `commuteId` · `date` · `departureLocal` | The day. |
| `status` | `OPEN` · `ACCEPTED` · `CLOSED`. |
| `recipientsCount` | How many members were offered it. "Seat offered to 2 members". |
| `acceptedBy` | `{seatRequestId, publicFirstName}` of who got it, or `null`. |
| `members[]` | `{offerId, seatRequestId, publicFirstName, status}`, where `status` is `OFFERED` · `CONFIRMED` · `OFFER_CLOSED`. |

🔒 **A decline is never shown.** A member who declined reads `OFFERED` until someone accepts, then
`OFFER_CLOSED`, the same as everybody else who missed it.

⚠️ Someone who accepted is no longer on that weekday's waiting list, so her "Confirmed" card comes from
`members[]` here. A weekly offer is one item per date.

#### `GET /driver/commutes/{commute}/waitlist/by-day` — active, profile complete

The waiting list **by weekday** (D-18, D3.8–D3.8d), one item per weekday the trip runs. Not paginated. `404` for
anybody else's trip.

```json
[ { "weekday": "tue", "seatsTaken": 3, "seatsTotal": 3,
    "booked": [ { "membershipId": "…", "firstName": "Sara", "pickupLabel": "Rehab Gate 2",
                  "note": { "kind": "cant_come", "date": "2026-10-20" } } ],
    "waiting": [ { "seatRequestId": "…", "firstName": "Nadia", "joinedAt": "2026-09-14", "rating": 4.8,
                   "bookedDays": ["thu"], "offer": { "status": "OFFERED", "date": "2026-10-20", "firstToTake": true } } ] } ]
```

| Field | Means |
|---|---|
| `seatsTaken` · `seatsTotal` | On that weekday's next drive. |
| `booked[]` | Riders booked on that weekday, soonest first. `membershipId` is what a swap sends as `outMembershipId`. `note`: `cant_come` with `date` (her next one is cancelled), `from` with `date` (her seat starts later), `since` with `month` (`YYYY-MM`), or `null`. |
| `waiting[]` | **In the order they joined** — there is no position. `bookedDays`: weekdays she already rides on this trip. `rating` as a passenger, or `null`. |
| `offer` | Her open seat offer on that weekday, or `null`. `firstToTake: false` is a swap head start ("waiting for her answer"); `true` means everyone was offered it. |

The header reads "First to take a seat gets it" (P-19). ≤ 12 queries.

#### `DELETE /driver/waitlist/{seatRequest}` — active, profile complete

Removes her from this trip's waiting list, every weekday (D-18). Her open offers are withdrawn. A request that was
only waiting ends `REJECTED`; a rider booked on other days stays `APPROVED`. She gets **`removed_from_waitlist`**
and is shown other rides. Answers the seat-request shape plus **`meta.undo: {token, until}`** (1.13): the push waits
for `until`, and `POST /undo/{token}` puts her back on the same weekdays with the same join dates. `404` for a
request that is not on his list.

#### `GET /driver/commutes/{commute}/swaps/preview` — active, profile complete

What a swap would do (D-18, D3.8c), before he confirms. Query: the `POST` body below without `reason`. Answers
`{startsDate, hoursAway, allowed, nextPossibleDate, outRiderOtherDays[]}`: the first ride it touches, how far away it
is, whether it is at least `fees.driver_cancel_free_hours` (16) away, and if not the next date that is (weekly
only). `outRiderOtherDays` are the weekdays the leaving rider keeps ("She only rode Tuesdays, so she has no seats
left with you" when empty). Same refusals as the `POST`, except that too late is `allowed: false` here.

#### `POST /driver/commutes/{commute}/swaps` — active, profile complete

Swaps a waiting rider in for a booked one (D-18, BC-6). **Request:**

```json
{ "inSeatRequestId": "…", "outMembershipId": "…", "scope": "every_weekday", "weekday": "tue", "date": "2026-10-27", "reason": "Late three times this month" }
```

`scope` is `every_weekday` (with `weekday`; `date` optional, the first Tuesday it applies to) or `one_date` (with
`date`). `outMembershipId` is the booked row's `membershipId` from the by-day list; `inSeatRequestId` must be on that
weekday's waiting list. `reason` is required and **only YuGo sees it** (never returned).

- Allowed only **≥ 16 h** (`fees.driver_cancel_free_hours`) before the first ride it touches, else
  **`409 SWAP_TOO_LATE`** with `fields.hoursAway` and `fields.nextPossibleDate` ("Swap every Tuesday from Tue 27 Oct").
- **`409 SWAP_RIDER_NOT_BOOKED`** when the leaving rider has no booking on that weekday (or date).
- **No fee for anybody, and nothing on either record.**
- Answers `201` with `{id, scope, weekday, startsDate, status: "SCHEDULED", appliesAt, appliedAt, in: {seatRequestId,
  firstName}, out: {membershipId, firstName}}` and **`meta.undo`** (1.13). The leaving rider is told
  (`seat_swapped_out`) when the undo window ends; Undo cancels the swap and the push.
- It **applies** 16 h before her first touched ride (the `swaps:apply-due` sweep, every 15 min): her bookings from
  that date become `REMOVED_BY_SWAP`, the weekday leaves her weekly seat (she never gets it back), and the seats are
  offered to the chosen rider **alone first** (`firstToTake: false`). It goes to everyone on the list when she
  declines, after 60 min, or 12 h before the ride (P-19). The driver gets `swap_offer_taken` when it is taken.

#### `DELETE /driver/seat-offers/{offer}` — active, profile complete

Takes back an offer **nobody has accepted**. Returns the offer with `status: WITHDRAWN`. Taking back a swap head
start offers the seat to everyone waiting that day at once.

Once accepted it is a booking, and taking that back is a driver cancellation with its fees and
reliability impact — not an undo. So an accepted or closed offer answers `409 SEAT_OFFER_CLOSED`.

#### `GET /driver/commute-occurrences/{trip}/navigation-route` — active, profile complete

🔴 **The driver's map, and the `View Route in Google Maps` button.** Her start, every confirmed
passenger's two agreed points in the order she reaches them, and her end.

**The point count is `2 + 2N`.** Start + End = **2**. One confirmed passenger = **4**. Two = **6**.
Published as `pointCount` so you do not have to count, and so the screen can say "4 stops".

> 🔴 **Do NOT assume the order is `Start → A pickup → A drop-off → B pickup → B drop-off → End`.**
> It frequently is not. Stops are ordered by how far along the driver's route each point sits, so
> shared journeys **interleave** — B may be collected and set down inside A's ride. The one
> invariant you can rely on is that each passenger's pickup precedes **her own** drop-off. Render
> `stops` in the order given; never re-sort it.
>
> Nothing is deduplicated. Two riders collected at the same corner are two stops, because they are
> two people to wait for and two attendance decisions.

| Field | Means |
|---|---|
| `status` | `CONFIRMED` here. The preview endpoint below returns `PREVIEW_NOT_CONFIRMED`. |
| `stops[].kind` | `DRIVER_START` · `PASSENGER_PICKUP` · `PASSENGER_DROPOFF` · `DRIVER_END`. The driver's two endpoints are **not** passenger stops — a rider collected at the driver's start point still has her own `PASSENGER_PICKUP` there. |
| `stops[].sequence` | 0-based driving order. |
| `stops[].bookingId` · `passengerFirstName` | Null on the driver's own endpoints. The first name, as everywhere else — never a full name. |
| `stops[].lat` · `lng` · `label` | Exact. She has to drive there, and she accepted every one of these. |
| `stops[].etaAt` | When she is expected. **Measured**, not apportioned: each leg is routed and the ETAs are the running sum. Null when the day has no departure time or a leg could not be routed — we do not invent one. |
| `stops[].legDurationSeconds` · `legDistanceMeters` | The leg **into** this stop. Zero on the first. They sum to `durationSeconds` / `distanceMeters`. |
| `stops[].etaAt` while the run is live | 🔴 **Recalculated on every read once the run has started** (`etasAreLive: true`): the next stop is routed from the car's latest position, the stops after it follow with their measured leg times. Never in the past. Without a position in the last 5 minutes it counts from the last stop reached (or the start). Before the start it is the planned time above. Cached for 30 s, so polling every 30 s costs one route. |
| `stops[].reachedAt` | Null means still to come. A pickup is marked reached by `check-in` or `no-show`, a drop-off by a drop-off or an early exit. This is the one value that is not derived, and it survives every rebuild. `DRIVER_START` reads as reached from the moment the run started. |
| `stops[].arrivedAt` | `PASSENGER_PICKUP` only: when the driver marked **I've arrived** there (`POST /trips/{trip}/wait-timers`). The stop stays next (not reached) while he waits for her; it is reached when she boards or is marked a no-show. Null elsewhere. |
| `nextStopIndex` | Index in `stops` of the next stop: the first not reached, skipping `DRIVER_START`. Null when every stop is reached. Use it as "next"; don't work it out yourself. |
| `nextStopDistanceMeters` | Road distance from the car to the next stop. Null without a live position. |
| `etasAreLive` | `true` once the run is underway and the ETAs are recalculated as above. |
| `polyline` · `distanceMeters` · `durationSeconds` | The whole run, summed from the legs. `polyline` is the day's road through `stops[]` in order, joined from the legs; `null` when the day's road was built more than 30 days ago. On `route-preview` it is the road **with** her two points. Draw it when present; ask Google through `stops[]` only when it is `null`. |
| `googleMapsDirectionsUrl` | Open this for the external map. **Can be null** — see below. |
| `exceedsWaypointLimit` · `waypointLimit` · `segments` | The fallback. |

> 🔴 **`googleMapsDirectionsUrl` is null when the itinerary is longer than one Maps link can carry**
> (`waypointLimit` intermediate stops, 9 today). We deliberately do **not** build a link Maps would
> silently truncate: a driver who opens a route that looks complete and is missing two passengers
> finds out when somebody is still standing on a kerb. Use `segments` instead — consecutive links,
> each inside the limit, **each starting where the previous one ended** so following them in order
> drives the whole route. When it fits, `segments` holds exactly that one URL.
>
> ⚠️ Google Maps validates **nothing**. It is a map with a route on it. Every rule about whether
> that route is acceptable — the detour, the promises to existing riders, the schedule — was decided
> by us before the link existed. Do not present it as approval.

The itinerary is recomputed when the bookings on the day change, so this can be slower on the first
read after an accept or a cancellation. Call it again after either.

#### `GET /driver/seat-requests/{seatRequest}/route-preview` — active, profile complete

What the run **would** look like if she accepted this pending request: the confirmed stops plus the
request's two points. Same shape as above, with two differences.

| | |
|---|---|
| `status` | 🔴 **`PREVIEW_NOT_CONFIRMED`.** Show it as a proposal. |
| `stops[].isProposed` | True on exactly the two points being proposed. `stops[].id` is null throughout — these rows do not exist, so there is nothing to act on. |

The response also carries **`impact`**, the same object as on the inbox row. The day previewed is the
next requested weekday for a recurring request, and `tripDate` says which.

Nothing is written. The official itinerary stays at its current point count until she accepts —
four points can appear here while `navigation-route` still returns two.

##### Drawing the road (items 47, 51, 2026-11-24)

Since 2026-11-26 the server sends each road as `polyline` again (Google encoded), so the app draws it and makes no
Routes call. When `polyline` is `null` the app asks Google itself through `stops[]` in order. Both use the **same
request settings**, so what is drawn is what was measured:

| Google Routes field | Value |
|---|---|
| `travelMode` | `DRIVE` |
| `routingPreference` | `TRAFFIC_UNAWARE` |
| `computeAlternativeRoutes` | `false` |
| `polylineQuality` | `OVERVIEW` |
| `intermediates` | the stops between the driver's start and end, in `sequence` order, as stopovers |

"Your road now" is the stops without `isProposed`; "with her" is all of them. `impact.addedMinutes` and
`impact.addedMetres` are the difference between those two, each leg measured with the settings above. The only call that uses traffic is the computed leave time of an
arrive-by day (`TRAFFIC_AWARE` with a departure time); nothing a map draws depends on it.

> 🔒 **Both of these are driver-only, and a passenger gets `404`.** The payload is every other
> rider's pickup and drop-off: front doors and workplaces. A passenger's own points come back on her
> own booking and her own seat request, and nowhere else.

#### `GET /my-bookings` — active, profile complete, paginated

**Since 2026-11-04 (TRIPS-20, TRIPS-21):** each booking's `trip` carries **`promisedArrivalAt`** (UTC)
and **`promisedArrivalLocal`** (`HH:MM`), both `null` on a day with no promise; and each booking
carries **`membership`** — `{ committedDaysMask, commitment: "one_ride" | "every_week", status }` of
her group membership on that commute, or `null` on a seat with no group (or after she left). Group
the Upcoming tab by `commuteGroupId` and draw "Every Sun, Tue, Thu" from `committedDaysMask`.

The caller's seats, newest first. See 4.7. Every item carries the History fields — `commuteId`,
`originLabel`, `destinationLabel`, `driver` (first name only) and the pickup/drop-off as
`meetingPoint`/`dropoffPoint` (HISTORY-1) — and `myRating` (HISTORY-4), so a History card needs no
second call.

**Past rides (P-34):** every booking carries `outcome` (`completed` · `cancelled_by_you` · `missed` ·
`ended_early` · `null` for the others), and the history list adds `rateBy` (when the rating window closes,
on a ride she has not rated yet; `null` otherwise) and `warning` (`{kind, feePiastres, status:
counted|disputed|removed}` for "Late cancel · warning only" or "Warning · disputed, removed"; `null` when
the ride left none). "Ride again" opens the trip page.

**`?scope=`** (HISTORY-2) — filtered on the server, so a page and `meta.hasMore` describe the list
you show:

| Request | Returns | Order |
|---|---|---|
| `?scope=past` | Only `COMPLETED` · `CANCELLED_BY_PASSENGER` · `CANCELLED_BY_DRIVER` · `NO_SHOW` · `EXPIRED` · `ENDED_EARLY` · `EXITED_DUE_TO_DRIVER_DELAY` | **Newest first by when the seat ended**: a cancelled seat by `cancelledAt`, every other one by its trip's departure. Since 2026-11-15; before, a cancelled seat sorted by its own day, so weeks of seats cancelled by a pause sat above the ride she finished today |
| `?scope=upcoming` | Only `PENDING` · `CONFIRMED` on journeys not yet departed, or departed and still on the road | **Soonest journey first** |
| no `scope` | Everything, as before | Newest booking first |

Two optional filters (2026-11-16): **`groupId`** keeps only that commute group's bookings
(`commuteGroupId` on each row), and **`includeCancelled=1`** with `scope=upcoming` also returns her own
day cancels (`CANCELLED_BY_PASSENGER`) whose journey has not departed, in the same date order. The
group screen's "Your next days" is `?scope=upcoming&groupId={group}&includeCancelled=1&perPage=3`.

Unknown `scope` → `422 VALIDATION_FAILED`. A seat still `CONFIRMED` on a morning that has passed
without the run starting is in **neither** list until the day's sweep settles it.

#### `GET /driver/bookings` — active, profile complete, paginated

Every seat the caller has approved. The largest list in the API. Optional filters: `commuteId`,
`tripId`, and `status` as a comma-separated list. Adds `passenger` (first name only).

Every row also has (items 35, 54; 2026-11-24): `commitment` (`one_ride` · `every_week`), **`requestedDaysMask`** (the
weekdays she rides; her request's mask, else her membership's `committedDaysMask`, else `null`), `pickupEtaAt` /
`pickupEtaLocal`, **`dropoffEtaAt` / `dropoffEtaLocal`** (when the car should reach her drop-off that day, from the
day's itinerary, else from the route; `null` when neither can say), `commuteGroupId` and `tripDate`.

#### `GET /driver/trips?scope=upcoming|past` — active, profile complete, paginated

One list of the driver's days across all commutes, optional `commuteId`. `upcoming` is oldest first and
leaves out paused commutes. `past` is newest first: `COMPLETED`, `CANCELLED` and `EXPIRED`. Each row has
`id`, `commuteId`, `tripDate`, `departureLocal`, `promisedArrivalLocal`, `status`, `originLabel`,
`destinationLabel`, `seatsTotal`, `seatsTaken`, `seatsAvailable`, `seatPricePiastres`,
`driverSharePiastres`, `passengerCount`, `durationSeconds`, `ratingAverage`, `cancelledBy`
(`DRIVER` · `PLATFORM` · `null`), `passengersNotified` and `expiredAt`.

#### `GET /bookings/{booking}` — active, profile complete

**`returnOptions`** (P-11, her own booking only; same shape as on `GET /seat-requests/{seatRequest}`).

Visible to its passenger or its driver; **404 for anybody else**, because a 403 would confirm the
id exists. Carries the same History fields as `GET /my-bookings`, so the past trip screen is one call.

**Ride day (M4, her own booking only):** `phase`, `tripSessionId` (for the private trip channel), `live` and
`pickupWalkMinutes`, built by the same code as `GET /home` → `nextJourney`, so the two always agree: `phase` and
`live` are exactly `nextJourney.phase` and `nextJourney.live` (`live` is `null` outside the live phases), and
`pickupWalkMinutes` is `nextJourney.pickup.walkMinutes`. `routePolyline` (encoded, or `null`) is her part of the run's
stored road, her pickup to her drop-off, for the on-board map (no routing call; `null` unless the booking is
confirmed). Absent when the driver reads the booking.

The detail also carries (P-32, step 4):

| Field | Meaning |
|---|---|
| `card` | A-01 card. Hers is worked out in one place for this call, `GET /home` (`nextJourney.card`) and Activity (`target.card`), so they agree: the live ride (`driver_on_the_way` · `driver_waiting` · `on_board` · `driver_running_late`), `today`, `booked`, `trip_pausing` (her trip is pausing), `trip_deleted` (a deleted trip), `seat_swapped_out`, `driver_cancelled`, `checking_dispute` (her no-show dispute is open). The driver sees `rider_booked` · `drive_done`. |
| `displacementReason` | On a `CANCELLED_BY_DRIVER` booking the trip took away: `commute_paused` · `commute_deleted`; else `null`. |
| `pausedFrom` | While her trip is pausing (P6.7a): the first day off. `null` otherwise. |
| `lastRideBeforePause` | `{ date, pickupLocal }` — her last ride before `pausedFrom`, or `null`. |
| `stillYours` | On a `REMOVED_BY_SWAP` booking (P6.4): `{ daysMask, pickupLocal, pricePiastres }` — the days she keeps with this driver, or `null` when none are left. The driver's reason is never sent. |
| `timeChange` | Her own booking only (PTimeKept): the driver's time change that touches this ride, or `null`: `{proposalId, status (pending · applied), response (keep · leave · null), effectiveFrom (Y-m-d), newPickupLocal, newArrivalLocal (Y-m-d H:i:s or H:i:s), answerBy (ISO, `null` once applied)}`. A pending change shows until it is applied or withdrawn; an applied one she kept shows for 14 days on rides from `effectiveFrom`. Open it with `GET /change-proposals/{proposal}` (`proposal` = `proposalId`). |
| `unpaid` | Her own booking only (PUnpaid, P-41): the driver said she didn't pay this ride, or `null`: `{id, amountPiastres, status (OPEN · ON_HOLD · COLLECTED · OVERTURNED · MOVED_TO_DEBT), settleBookingId (the ride it is added to), settleDate (Y-m-d), disputeBy (ISO: until that ride's pickup, while she can still say "I paid"), answerBy (ISO, when YuGo answers her "I paid")}`. While it is `OPEN` the booking's `card.reason` is `unpaid_reported` (`NEEDS_YOU`, or `WAITING` with step `checking` once she disputed). |
| `seatMove` | Her own booking only (P-32, D-36): a car change moved her seat to this weekday, or `null`: `{fromWeekday, toWeekday, declinable}`. **Keep my day** calls `POST /bookings/{booking}/seat-move/decline` while `declinable`. |
| `alternatives` | Other rides on her route: `{ count, fromDate }` for a pause or a delete, `{ count, weekday, aroundLocal }` for a swap; `null` when nothing changed. |

#### `PATCH /bookings/{booking}/pickup-note` — active, profile complete

Her note to her driver about where she waits (TRIPS-17), e.g. "I'll wait by the pharmacy".
**Request:** `{ "note": "…" }` — up to 200 characters; `null` or `""` clears it. Returns the
booking. Both sides read it as **`pickupNote`** on the booking.

| Refusal | When |
|---|---|
| `422 CHAT_CONTACT_INFO_NOT_ALLOWED` | A phone number, email or social handle in it — the same rule as the trip chat. |
| `409 CONFLICT` | The seat is no longer `PENDING` or `CONFIRMED`. |
| `404 NOT_FOUND` | Not her booking (the driver cannot edit it). |

#### `GET /bookings/{booking}/cancel-preview` — active, profile complete

What cancelling **her own** seat now would cost her (TRIPS-18), from the same rule the cancel runs
(PAY-21). Call it when the cancel sheet opens. The driver gets `404`: his previews are
the Manage sheet's (4.5).

```json
{ "feePiastres": 1425, "reason": "late_cancel_fee", "warning": true, "rung": 2, "waivedIfRefilled": true,
  "freeUntil": "2026-10-14T17:15:00+00:00", "freeUntilLocal": "2026-10-14 19:15:00", "percent": 12.5,
  "next": { "feePiastres": 1593, "percent": 18.75 } }
```

`reason: "driver_running_late"` with `feePiastres: 0` and `warning: false` (P-27): the driver said he is running late,
so cancelling today is free and counts against him. The cancel then leaves the booking `EXITED_DUE_TO_DRIVER_DELAY`
(`cancelledReason: driver_running_late`).

`reason: "pickup_moved_earlier"` with `feePiastres: 0` means her pickup moved more than 10 minutes earlier than she agreed to, so she cancels free (PAY-21). Show **Cancel free**. She is told of the new time by `pickup_moved_earlier`.

| Field | Means |
|---|---|
| `feePiastres` | The amount, or `0`. |
| `reason` | `none` (outside the 12 h window: free) · `late_cancel_warning` (goes on her late-cancel counter, no money this time) · `late_cancel_fee` (money). |
| `warning` | `true` when it counts on her late-cancel counter. |
| `rung` | Her step on that counter (1 = first), or `null` outside the window. |
| `waivedIfRefilled` | `true` when the fee is dropped if somebody from the waiting list takes the seat before departure (R-8). Say so on the sheet. |
| `freeUntil` · `freeUntilLocal` | Until when cancelling is free: `fees.late_cancel_hours` (12) before departure (P-28). |
| `percent` | The share of the ride this cancel costs, from settings (`0` when free). |
| `next` | `{feePiastres, percent}`: what her **next** late cancel would cost ("Next late cancel · 7.5% of the ride · EGP 6.40"). |

#### `POST /bookings/{booking}/attendance` — active, profile complete, passenger only · `Idempotency-Key`

The evening check's **Yes, I'm coming** (P-22). **Request:** `{ "answer": "coming" }` (the only value). Returns the
booking with `attendanceAnswer: "coming"`. `409 BOOKING_NOT_CANCELLABLE` once the day is not booked, already started
or past. The driver sees the answer on his plan and in his 22:00 summary.

#### `POST /bookings/{booking}/skip` — active, profile complete, passenger only · `Idempotency-Key`

**Skip tomorrow** (P-22). Cancels that day with the normal cancel rules (free more than 12 h ahead, a late cancel
inside them; see `cancel-preview`). The booking comes back `CANCELLED_BY_PASSENGER` with
`cancelledReason: "declared_away"` and `attendanceAnswer: "away"`. On the ride day the driver is told
`rider_cant_come_today` (D-24) and her stop, her cash and the times drop out of his plan.

#### `POST /bookings/{booking}/unpaid-report` — active, profile complete, **driver only**

"Rana didn't pay? Tell us" (D-27, P-41). Allowed once per booking, on a `COMPLETED` or `ENDED_EARLY` ride not ticked
paid, until `trip.dispute_window_hours` (24) after her drop-off; otherwise `409 UNPAID_REPORT_NOT_ALLOWED` with
`error.fields.reason` `not_ridden` · `marked_paid` · `window_closed` · `already_reported`. Returns `201` with the
unpaid ride:

| Field | Means |
|---|---|
| `id` | The entry id. The passenger's **I paid** is `POST /unpaid-rides/{unpaidRide}/paid` with the unpaid ride `id` (4.16). |
| `type` | `unpaid_ride`. |
| `bookingId` · `settleBookingId` | The unpaid ride, and her next confirmed ride with this driver it is added to (or `null`). |
| `amountPiastres` | The ride price. |
| `status` | `OPEN` (on her next ride) · `ON_HOLD` (she said she paid, staff check) · `COLLECTED` · `OVERTURNED` · `MOVED_TO_DEBT`. |
| `settleBy` | With no ride with this driver by then (`debt.unpaid_ride_settle_days`, 14), it becomes her debt to YuGo and the driver is credited. |
| `disputedAt` · `answerBy` · `decision` · `decidedAt` | Her "I paid" and the staff decision (`upheld` · `overturned`). |

She gets `unpaid_reported`. The amount goes on her next ride with him as **`owedRidesPiastres`** — never in
`feeLinePiastres`: it is the driver's money. The YuGo fee for that ride was already counted on its own drive.

#### `POST` / `DELETE /bookings/{booking}/live-activity` — active, profile complete, passenger only

Registers her iOS Live Activity or Android ongoing notification (A-05). **Request:** `{ "pushToken", "platform": "ios" | "android", "fcmToken" }`.
iOS: `pushToken` is the activity's APNs push token and `fcmToken` (required on iOS) is the device's FCM registration
token; FCM HTTP v1 sends to `fcmToken` with `pushToken` as `apns.live_activity_token`. Android: `pushToken` is the FCM token
of the ongoing-notification channel; `fcmToken` is not needed. `201` with `{id, bookingId, tripId, platform, endedAt}`;
a second registration replaces the first. `DELETE` ends it. The server sends updates only when the phase changes or
the ETA moves by `trip.live_activity_min_eta_change_minutes` (1), at most one per `trip.live_activity_min_interval_seconds`
(15), and ends it on drop-off, cancel, end early or no-show. Content: `{ phase, driverFirstName, etaMinutes,
pickupLocal, pickupLabel, walkMinutes, progressPercent, vehicle {make, model, colour, plateNumber} }` (`progressPercent`:
the same value as `GET /home` `nextJourney.live.progressPercent`, `null` outside the live phases).

#### `PATCH /bookings/{booking}/cancel` — active, profile complete

**Request:** `reason` (optional). **The passenger's own booking only** (`404` for the driver and anybody else):
the design gives the driver no way to remove one booked rider except a swap (D-18, BC-17); he cancels a whole day
from the Manage sheet (4.5).

Releases the seat under the same lock that takes it. Within **12 hours** of departure it is a late cancel on her
own counter (see `GET /account/warnings`): a warning first, then a share of the seat, held until departure and
**dropped if somebody from the waiting list takes the seat**. Earlier is free. `cancellationFeePiastres` on the
booking stays `0`; the fee is on the ledger (4.16).

#### `POST /bookings/{booking}/dispute` — active, profile complete

**Request:** `reason`: `i_was_at_pickup` · `driver_not_at_point` · `something_else` (P-29), and `note` (5–255 characters;
required with `something_else`). The answer's `noShow.dispute` has `reason` (the code) and `passengerNote`.

"That's not right" on the trip receipt. See 4.9 — this is the safeguard that makes the driver's
attendance decision acceptable, and it is the passenger's only move.

**Answer:** `201` with the booking, as `GET /bookings/{booking}` returns it: `paymentStatus: DISPUTED`
and, on a no-show, `noShow.dispute` filled. No second call needed.

| Refusal | When |
|---|---|
| `409 ATTENDANCE_NOT_DISPUTABLE` | Nobody recorded her yet. `error.fields.currentStatus`: `PENDING`, or `NONE` when the booking has no attendance row (never on a run). |
| `422 ATTENDANCE_DISPUTE_WINDOW_CLOSED` | More than 24 hours (the `trip.dispute_window_hours` setting) since `confirmedAt`. `error.fields.closedAt` says when it closed. |
| `409 ATTENDANCE_ALREADY_DISPUTED` | She already disputed it (`error.fields.dispute: ALREADY_RAISED`). |
| `422 VALIDATION_FAILED` | `reason` under 10 or over 255 characters, in `error.fields.reason`. |
| `404` | Not her booking (the driver included). |

#### `noShow` on her booking

On `GET /bookings/{booking}` and every row of `GET /my-bookings`, **to the passenger only** (the
driver's view has no `noShow` key; he has the attendance list). `null` unless the driver marked her a
no-show. It is set as soon as he marks her, while the booking is still `CONFIRMED` on Live trip, and
stays once the booking is `NO_SHOW`.

```json
"noShow": {
  "driverArrivedAt": "2026-11-15T05:06:00+00:00",
  "driverArrivedAtLocal": "2026-11-15 07:06:00",
  "waitedMinutes": 5,
  "ordinal": 1,
  "confirmedAt": "2026-11-15T05:12:00+00:00",
  "disputableUntil": "2026-11-16T05:12:00+00:00",
  "dispute": {
    "status": "OPEN",
    "reason": "i_was_at_pickup",
    "passengerNote": "I was at the gate from 7:00.",
    "disputedAt": "2026-11-15T06:01:00+00:00",
    "resolution": null,
    "resolvedAt": null,
    "note": null
  }
}
```

| Field | |
|---|---|
| `driverArrivedAt` · `driverArrivedAtLocal` | When the driver said he arrived at her pickup (P-29). |
| `waitedMinutes` | How long he waited before marking her. |
| `ordinal` | Her missed-ride count on the no-show ladder (1 = first, "only a warning"). |
| `confirmedAt` | When the driver marked her. |
| `disputableUntil` | Show **Dispute** while this is set. `null` once the window has passed or she already disputed. The window is the server's setting; don't compute it. |
| `dispute` | `null` until she disputes. |
| `dispute.status` | `OPEN` · `DECIDED`. |
| `dispute.reason` · `dispute.passengerNote` · `dispute.disputedAt` | Her reason code, her note, and when she sent them. |
| `dispute.resolution` | `upheld` (the no-show stays) · `overturned` (removed) · `refunded` (removed, and the seat is marked refunded). `null` while open. |
| `dispute.resolvedAt` | When staff decided. |
| `dispute.note` | Up to 255 characters from staff to her, or `null`. Show it as a message from the team, `dir="auto"`. |

What a decision moves:

- **upheld:** `paymentStatus` goes back to `NOT_DUE` (a no-show never owes the fare). The no-show fee stays on her debt.
- **overturned / refunded:** the no-show stops counting on her fee ladder, its fee comes off her debt
  (dropped if not yet charged, credited back if it was), and its reliability event is reversed.
  `paymentStatus` becomes `NOT_DUE` (overturned) or `REFUNDED` (refunded).
- The fee is never on this booking's `feeLinePiastres`: it rides on her **next** ride, so that line
  is where you see it drop.
- She gets `no_show_dispute_decided` (4.14). The booking `status` and the attendance `status` stay
  as they were; read the decision from `noShow.dispute`.

---


#### The seat-request shape

| Field | Meaning |
|---|---|
| `id`, `commuteId`, `tripId` | `tripId` is set for a trial request. |
| `status` | `PENDING` · `APPROVED` · `REJECTED` · `WAITLISTED` · `WITHDRAWN` · `EXPIRED` · `CLOSED_DATE_PASSED` · `COMMUTE_ARCHIVED` · `COUNTEROFFERED` · `COUNTEROFFER_DECLINED` · `ENDED`. `ENDED` means the approval outlived the membership it created — it frees the slot so the person can ask to rejoin. `EXPIRED` is now only an unanswered request on a moving car (3 minutes) or a day the driver called off; `CLOSED_DATE_PASSED` is a one-day request whose day went by; `COMMUTE_ARCHIVED` is a deleted commute. |
| `bookingId` | On her own `APPROVED` request: the booking "See your ride" opens, the next upcoming confirmed ride it made. `null` otherwise, and once none is upcoming. |
| `kind` | 🔴 `seat_request` · `waitlist_application` — what she is asking for (see "A full day" above). Branch on it in both apps. |
| `hasOtherConfirmedCommute` | Only on `GET /driver/seat-requests`; absent elsewhere. |
| `pickup` | `{lat, lng, label, source, suggestionId, estimatedAt, estimatedLocal}` — the point she chose; `source` is `driver_suggestion` · `custom_map` · `driver_counteroffer`. `estimated*` (DISCOVER-13): when the car should reach it on the day in view — **her own view only**, `null` in the driver's. |
| `dropoff` | `{lat, lng, label, source, suggestionId, estimatedArrivalAt, estimatedArrivalLocal, promisedArrivalLocal}` — `promisedArrivalLocal` is the driver's promised arrival at the end of his route that day. |
| `counteroffer` | **Present only once the driver has proposed one**: `{pickup, dropoff, note, allowKeep, askedPoint, suggestedPoint, sameArrival, answerBy, at, answeredAt}`. Only the end he moved is set in `pickup`/`dropoff`; the other is `null`. `askedPoint` / `suggestedPoint` are `{label, lat, lng, walkMinutes, pickupLocal}` (walk from her `origin`, `null` without one; `pickupLocal` `HH:MM` on her first ride day). `sameArrival` is `true` when the suggestion is one of his own stops (no detour). `allowKeep` (P-18): he agreed to her own pickup too, so show **Keep {her stop}** next to Accept. |
| `requestGroupId` | Both legs of a "both ways" request share it (P-10); `null` otherwise. |
| `returnLeg` | The other leg: `{seatRequestId, commuteId, status, pickupLabel, pickupLocal, dropoffLabel}`, or `null`. |
| `declineReason` | `{code, note}` after a decline (P-17): `code` is `car_full` · `pickup_off_road` · `different_time` · `other`; `note` the driver's text or `null`. "Her car is full on Sun 18 Oct. Nothing was booked or charged." |
| `origin` | `{lat, lng, label}` she sent, or `null`. |
| `card` | The A-01 card (1.15), for her or for the driver, from the same resolver as Home. |
| `commute` | **Her own view only** (DISCOVER-13), for the pending-request (F3P-51) and counteroffer (B09) screens: `{originLabel, destinationLabel, tripId, tripDate, departureAt, departureLocal, seatPricePiastres, driver, vehicle}`. The day is the one she asked for, or — recurring — the commute's next day on her weekdays. `driver` is a `person`; 🔒 no plate. Absent in the driver's inbox. |
| `commitment` | `one_ride` · `every_week`. |
| `requestedDaysMask` | For recurring. |
| `seats` | 1–4. |
| `meetingPreference` | `gate` · `street` · `landmark` · `custom`. |
| `introMessage` | As they typed it. Filtered for abuse and phone numbers on the way in. |
| `paymentType` | `cash` · `online`. |
| `agreedToRulesAt` | **A moment, not a flag** — in a dispute what matters is when they agreed. |
| `waitingWeekdays` | The weekdays she is on the waiting list for (`sat` … `fri`), `[]` when she waits on none. A booked weekly rider can wait on other weekdays (`APPROVED` with a non-empty list). There is no position. |
| `responseNote` / `respondedAt` | The driver's answer. |
| `answerBy` · `answerByLocal` | The answer deadline (P-14): UTC and Cairo local. `null` on a waiting-list place and on a closed request. Three minutes out on a request to a car already moving. |
| `endedAt` | When it closed (expired, declined, withdrawn, …); `null` while open or booked. |
| `passenger` | A `person` (5.1), on the driver's inbox. |

#### The scheduled-trip and booking shapes

**Trip** — one bookable day. Passengers always book these, never a recurrence rule.

| Field | Meaning |
|---|---|
| `id` | Pass as `scheduledTripId`. |
| `tripDate` | The **local** day. |
| `departureAt` / `departureLocal` | Compute from the first; display the second. They do not differ by a constant across a DST change. |
| `status` | `SCHEDULED` · `PREPARING` · `EN_ROUTE` · `IN_PROGRESS` · `COMPLETED` · `CANCELLED` · **`EXPIRED`** (new — the morning was never driven, see 4.9). |
| `seatsTotal` / `seatsTaken` / `seatsAvailable` | Snapshotted when the day was generated — a later change to the commute does not retroactively move them. |
| `seatPricePiastres` | Snapshotted the same way. (`pricePerSeatPiastres`: deprecated alias, same value.) |

🛑 **`bookingDeadlineAt` is gone** (R-5): there is no booking cut-off, so a day takes requests until its
`departureAt`. Stop reading the field and remove any "book before 9 pm" copy.

**Booking** — one seat on one day.

| Field | Meaning |
|---|---|
| `id`, `tripId`, `commuteGroupId` | |
| `tripDate` | `YYYY-MM-DD`, the Cairo date of the day this seat is on. On every booking, including `bookings[]` from approve. Use it to find today's seat. |
| `vehicle` | `{make, model, colour, seats, plateNumber, plateShownFrom}` — the car to look for, the same shape as on `nextJourney`. On her own `GET /bookings/{booking}` it adds `untilDate` and `nextVehicle {make, model, colour, plateNumber, fromDate}` (PNewCar): when the driver keeps this car on her weekday only until a date, the last day in it and the car after it (`plateNumber` under the same rule); both `null` otherwise. Her first ride in a new car has `card.reason: new_car` until its day. On `GET /bookings/{booking}`, and `null` until the seat is `CONFIRMED` (BOOK-12). 🔒 **`plateNumber` is sent only from 00:00 Cairo on the ride's date, on a confirmed booking** (BC-16), otherwise `null`; `plateShownFrom` says when ("plate shown on the day"). |
| `attendanceAnswer` | Her evening answer: `coming` · `away` (she skipped) · `null` (P-22). |
| `owedRidesPiastres` | Unpaid rides owed **to this driver**, collected on this ride (P-41). Never part of `feeLinePiastres`. |
| `amountToPayPiastres` | What she hands over in cash: seat price + `feeLinePiastres` + `owedRidesPiastres` (P-24). "Have EGP 85 cash ready". |
| `cashStatus` | The driver's tick: `unknown` · `paid` · `unpaid` (D-27). |
| `runningLate` | `{minutes, newPickupLocal, newArrivalLocal}` once the driver said he is running late (P-27), else `null`. |
| `arrivedAt` · `arrivedAtLocal` · `arrivalDeltaMinutes` | When she was dropped off and how far from the promised arrival (negative is early): "7:53 AM · 2 min early" (P-26). `null` before arrival. |
| `keepRiding` | On `GET /bookings/{booking}` after a **one ride**: `{commuteId, daysMask, pickupLocal, days[] {weekday, date, state: open\|full}}` for "Keep riding every week" (P-26). `null` when she already has a weekly request or seat with this driver. |
| `commuteId` | The commute the booking belongs to — for "Ride again" and `GET /commutes/{commute}/reviews`. On `GET /my-bookings` and `GET /bookings/{booking}` (HISTORY-1). |
| `originLabel` · `destinationLabel` | The commute's start and end, as on `nextJourney` (`Rehab Gate 2` → `Smart Village B6`) — the History card's title. Same two endpoints. |
| `driver` | The driver as a `person` (5.1) — **`publicFirstName`**, badges, `rating`, `completedTrips`. 🔒 **Never a full name, phone or user id**; Block uses `otherPartyUserId`. `null` if the driver's account is gone. Same two endpoints. |
| `status` | `CONFIRMED` · `COMPLETED` · `CANCELLED_BY_PASSENGER` · `CANCELLED_BY_DRIVER` · `NO_SHOW` · `ENDED_EARLY` · `EXITED_DUE_TO_DRIVER_DELAY` · `REMOVED_BY_SWAP` (the driver gave her seat to a waiting rider, D-18: no fee, nothing on her record; push `seat_swapped_out`). `PENDING` and `EXPIRED` exist in the model but are **never sent today**. A run the driver never started (expired at +20 min) ends her booking as `EXITED_DUE_TO_DRIVER_DELAY` with `cancelledReason: "trip_expired"`: show that as "Expired, the driver never started". A booking is created **already `CONFIRMED`**: the driver has just approved a request she read, so leaving it pending would invent a second approval nobody performs. |
| `seatsReserved` | |
| `boardingCode` | 🔒 **Four digits, to check against the car at the kerb** — show it under the plate, as the design does. **Both the passenger and the driver see the same number**, so she can ask and the driver can confirm. One per journey, so it changes daily. `null` on bookings made before this shipped. 🔴 **It decides nothing**: `check-in` takes no code, attendance is the driver's tap (D18), and the Master Plan rejected a code for that job because "a PIN fails when somebody is running for the car". **Never block boarding, payment or a no-show on it** — a flat battery must not lock somebody out of a car she has verified by plate and sight. |
| `price.seatPricePiastres` | One seat. |
| `price.totalPiastres` | What she pays: seat price × seats. |
| `price.driverSharePiastres` · `price.driverShareTotalPiastres` | 🔒 What the driver keeps, per seat and in all — **present only for the commute's own driver**, absent for the passenger (P-3). The commission and its rate are never sent. |
| `paymentType` | `cash`. `online` is refused with `422 PAYMENT_TYPE_NOT_AVAILABLE` until a payment provider exists (P-4). |
| `paymentStatus` | `NOT_DUE` (nothing recorded yet) · `PENDING` · `PAID` · `FAILED` · `REFUNDED` · `DISPUTED`. **Cash:** the passenger pays in the car; the booking turns `PAID` about **two hours after the driver confirms they travelled** (the delay lets a wrong tap be noticed). A no-show stays `NOT_DUE`. `DISPUTED` as soon as the passenger contests the attendance record, until staff decide. |
| `meetingPoint` | Her **pickup**: `{lat, lng, label, isExact}`, or **`null` for the standard point** — which is the run's origin. 🔒 Fuzzed to ~110m with `label: null` and `isExact: false` unless the booking is `CONFIRMED`, `COMPLETED`, `ENDED_EARLY` or `EXITED_DUE_TO_DRIVER_DELAY` — so a pending, expired or cancelled booking in History shows the area only. |
| `dropoffPoint` | Her **drop-off**, same shape and same rule; `null` = the destination. |
| `cancelledAt`, `cancellationFeePiastres` | `cancellationFeePiastres` stays `0`: the real fees are charged to the debt ledger, not here — show `feeLinePiastres` / `feeLineReason` on the booking and the debt screen (4.16). |
| `cancelledReason` | **Always a code, never anybody's words** (BOOK-41), on every booking that ended early. `null` while it hasn't. The list is in the table below. |
| `cancelledNote` | 🔒 The text the person typed, **only to the person who wrote it**: the driver sees his own note on `removed_by_driver` and `active_trip_cancelled`; the passenger sees her own on `passenger_cancelled` · `left_group` · `absence_planned`. Absent for everybody else. Support reads it on the dashboard. |
| `tripCancelReason` | Only with `active_trip_cancelled`: the category the driver picked on `cancel-active` — `breakdown` · `accident` · `emergency` · `other`. `null` otherwise. Never his note. |
| `wasAboard` | Only with `active_trip_cancelled`: `true` when she was in the car (the booking ends `ENDED_EARLY`), `false` when she was never collected (`CANCELLED_BY_DRIVER`). `null` otherwise. |
| `commitment` | `one_ride` · `every_week`, from the request that made the booking. Never `null`, also after she left the group. On every booking, so `nextJourney` too. |
| `otherPartyUserId` | 🔒 **The other person's user id — the driver's to the passenger, the passenger's to the driver — only once the journey is over** (`COMPLETED` · `ENDED_EARLY` · `NO_SHOW` · `EXITED_DUE_TO_DRIVER_DELAY`); `null` before. It is what the trip summary's **Block** sends (`POST /safety/blocked-users`). Before the trip there is no reason for either of you to hold a handle on the other, so don't cache it from anywhere else. |
| `pickupEta` / `pickupEtaLocal` | "Pickup around 7:55" (DISCOVER-14): when the car should reach her pickup that day. Once the day's itinerary is built it is the departure plus the legs up to her stop — **the same time her wait grace starts from**, and frozen with the itinerary at the 12h lock; before that, an estimate along the route. Present wherever `trip` is. |
| `myRating` | **Your own** rating of this journey — the same shape `POST /bookings/{booking}/rating` answers with (`id`, `stars`, `comment`, `tags`, `kind`, `isVisible`, `editableUntil`, …) — or `null` if you have not rated (HISTORY-4). 🔒 Never the other person's, and `null` says nothing about whether they rated. Show **Edit** only while `editableUntil` is set. On `GET /my-bookings` and `GET /bookings/{booking}`. |
| `trip` | The scheduled trip above, when loaded. |

**`cancelledReason` codes.** The list does not change silently; a new code is announced in the change log.

| Code | When | Status |
|---|---|---|
| `removed_by_driver` | An older removal of one rider (the route is gone, BC-17) | `CANCELLED_BY_DRIVER` |
| `day_cancelled` | The driver cancelled that day (`POST /commutes/{commute}/days/{date}/cancel`) | `CANCELLED_BY_DRIVER` |
| `commute_paused` | The driver paused the commute | `CANCELLED_BY_DRIVER` |
| `commute_deleted` | The driver deleted the commute, or the driver's account was deleted | `CANCELLED_BY_DRIVER` |
| `commute_ended` | The commute's schedule ended | `CANCELLED_BY_DRIVER` |
| `commute_stopped` | The platform stopped the commute: licence expired (COM-26), car suspended (COM-47), driver suspended (COM-37), unpaid commission, a review. One code on purpose: the passenger is not told which. "This trip can't run" | `CANCELLED_BY_DRIVER` |
| `cancelled_by_platform` | YuGo staff cancelled that one day. Show "Canceled by YuGo". No fee for her. Staff do it from the dashboard (ADM-09). |
| `vehicle_replaced` | The driver replaced the car | `CANCELLED_BY_DRIVER` |
| `swapped_out` | The driver swapped a waiting rider in for her (D-18). No fee, nothing on her record | `REMOVED_BY_SWAP` |
| `schedule_changed` | A time change (P-31) dropped that weekday from its start date. No fee for anyone | `CANCELLED_BY_DRIVER` |
| `time_change_left` | She left for free at a time change (P-31): her seats from its start date. No fee, nothing on either record | `CANCELLED_BY_PASSENGER` |
| `active_trip_cancelled` | The run was stopped after it set off (`cancel-active`); read `wasAboard` and `tripCancelReason` | `ENDED_EARLY` or `CANCELLED_BY_DRIVER` |
| `trip_expired` | The driver never started (+20 min) | `EXITED_DUE_TO_DRIVER_DELAY` |
| `not_started` · `passed_your_stop` · `late_for_pickup` | She left with no fee because the driver let her down (`exit-without-fee`), the same values as `driverDelay` | `EXITED_DUE_TO_DRIVER_DELAY` |
| `passenger_cancelled` | She cancelled | `CANCELLED_BY_PASSENGER` |
| `left_group` · `absence_planned` · `declared_away` | She left the group, planned an absence, or said she won't come | `CANCELLED_BY_PASSENGER` |
| `ended_early` | She ended her own ride early (`end-early`) | `ENDED_EARLY` |
| `switched` | Switch Commute | either |
| `blocked` | One of them blocked the other | either |
| `account_suspended` · `account_deleted` | Her account was suspended (conduct or debt) or deleted | `CANCELLED_BY_PASSENGER` |

Money on the driver-side codes: no cancellation fee and no fee line is ever charged to her
(`cancellationFeePiastres` and her fee lines stay `0`). One exception to "You won't be charged":
`active_trip_cancelled` with `wasAboard: true` and `tripCancelReason` `breakdown` · `accident` ·
`emergency` — if she rode more than 25 % of her route she pays that share of the fare (PAY-24), and
`price.totalPiastres` is already the reduced figure. 25 % or less, or reason `other`, she pays 0
(`paymentStatus: WAIVED`).

🔒 **The agreed seat price is frozen at approval.** A route, rate or car change never moves it. The split under it
can move: when staff change the YuGo fee rate or minimum, an unpaid confirmed booking keeps its seat price and only
the fee and what the driver keeps are worked out again (BC-15). And the meeting point is
**fuzzed to ~110m until the booking is confirmed** — a pickup point is often somebody's front
door, and a pending or cancelled booking has not earned it.

✅ **The price model is decided (D-03):** RAFEEQ computes the **seat price**, and the passenger pays it with nothing
on top for the commission. The commission is **taken out of the seat price**: `max(round(rate × seat), minimum)`
(20%, at least EGP 8), and the driver keeps `seat − commission` (EGP 85 → 17 and 68). Render the figures you are
given — never compute them.

## 4.8 Pickup points

> Agreeing where a passenger is actually picked up, when it is not the published meeting point.
>
> **Screens** 29 · **Shapes** —

#### `POST /commutes/{commute}/pickup-preview` — active, profile complete

**P-13** adds `pickupLocal` (`HH:MM` for the chosen point), `isDriverStop` ("Nour's own point · no detour") and `driverStops[] {id, label, walkMinutes, pickupLocal}` (her walk from the chosen point by walking directions).

**Request:** `lat`, `lng`, `label`, and optionally `scheduledTripId` — the day she is requesting
(a match result's `tripId` or an `otherDays[].id`); without it, the commute's next bookable day.

What a proposed point would cost the driver, **without creating anything**. Use it to warn before
the person commits.

| Field | Meaning |
|---|---|
| `addedMinutes` / `addedKm` | What THIS point adds. Computed by us from the route, never taken from the requester. |
| `runTotalMinutes` | The detour for the **whole run** including every already-approved pickup. This is the figure the limit is checked against. |
| `maxDetourMinutes` | The outer whole-trip limit in minutes (COM-40). |
| `withinLimit` | Whether a request would be accepted. Show the consequence before they ask. |
| `pointMeters` | How far this point is from the route. |
| `polyline` | The road from the driver's start through this point to his end, Google encoded. Draw it instead of asking Google; `null` when Google did not answer. |
| `tier` · `extraMinutes` | `on_way`, `far`, or `null` when a request can't be sent (grey the pin). Discover shows `on_way` under Matching and `far` under Other commutes, labelled "A bit far". |
| `tripId` · `estimatedPickupAt` · `estimatedPickupLocal` | "Pickup around 7:55" (DISCOVER-14): when the car should reach this point on that day — **an estimate**, the departure plus the point's share of the route's duration. `null` when the commute has no upcoming day. Once she is booked, read `pickupEta` on the booking. |

#### `POST /seat-requests/{seatRequest}/pickup-request` — active, profile complete

For a **new joiner**, before their seat is approved.

#### `POST /groups/{group}/pickup-request` — active, profile complete

For an **existing member** — "could you collect me somewhere else from now on". Use this one once
the seat is approved; the seat-request route refuses with `SEAT_REQUEST_NOT_PENDING`.

**Request (both):** `lat`, `lng`, `label`.

Refusals:

| Code | When | `error.fields` |
|---|---|---|
| `422 PICKUP_DETOUR_TOO_LONG` | Beyond the red tier (COM-40): more than 3 km from the route, or over 15 min for her or 30 min for the whole run. | `addedMinutes`, `runTotalMinutes`, `maxDetourMinutes`, `pointMeters`, `maxPointMeters` |
| `422 PICKUP_NOT_ON_COMMUTE` | The commute has `allowsCustomPickup: false`, or its route can't be read. | — |
| `409 PICKUP_ALREADY_REQUESTED` | She already has a `PENDING` or `SUGGESTED_ALTERNATIVE` request on this seat request / membership. | — |
| `409 SEAT_REQUEST_NOT_PENDING` · `409 GROUP_NOT_ACTIVE` | The seat request was answered / the membership ended. | — |

The point is measured as a **straight line to the published route** (the nearest point on the
polyline, not by road, not to the suggested points). The minutes are by road. `COMMUTE_SCHEDULE_LOCKED`
is never answered here: the 12-hour lock is checked when the change is **applied** (approve,
accept-alternative).

#### `GET /pickup-requests` · `GET /driver/pickup-requests` — active, profile complete, paginated

| Field | Meaning |
|---|---|
| `status` | `PENDING` · `APPROVED` · `SUGGESTED_ALTERNATIVE` · `REJECTED`. |
| `commuteId` · `commuteGroupId` · `seatRequestId` · `groupMemberId` | Which commute, group and seat request the row belongs to. A new joiner's row has `seatRequestId` and no group; a member's row has `commuteGroupId` and no seat request. |
| `tripId` · `bookingId` | The first day it would apply to: the seat request's day, or the member's next confirmed booking on this commute (`bookingId` is null for a seat request). |
| `passenger` | **Driver list only:** `{id, publicFirstName, avatarPath}`. |
| `currentPoint` | `{label, lat, lng, isExact}`: her pickup today (the member's next booking, or the seat request's chosen pickup). Null when there is none. |
| `label` | What she typed when she asked. |
| `proposedPoint` | `{label, lat, lng, isExact}`. 🔒 **Fuzzed until approved** — the driver sees the neighbourhood while deciding and the exact point once she has agreed to go there. `label` is the area ("Nasr City") until approved, then what she typed (or the area). |
| `alternativePlace` | `{id, label, lat, lng, isExact: true}` when the driver countered with a place; null otherwise. |
| `addedMinutes` / `addedKm` | Our measurement. |
| `runTotalMinutes` / `maxDetourMinutes` | The cumulative figure and the limit, so the driver decides with the whole picture. |
| `effectiveFrom` | `next_trip` today. |
| `alternativePlaceId` | Set when the driver countered with a different place (same as `alternativePlace.id`). |

**Filters (both lists):** `?status=PENDING` (comma-separate several), `?commuteId=`, `?commuteGroupId=`,
`?seatRequestId=`. The commute screen asks `GET /driver/pickup-requests?commuteId={id}&status=PENDING`.

#### `POST /driver/pickup-requests/{pickupRequest}/approve` · `/suggest-alternative` · `/reject` — active, profile complete

The three buttons on screen 29. `suggest-alternative` takes `placeId` and **moves nothing until
the passenger accepts**. Approving writes the agreed point onto **every** upcoming confirmed
booking at once (`meetingPoint` changes immediately, `{lat, lng, label, isExact: true}`, with the
`label` she sent), so the meeting point and the decision cannot disagree. Days created later for her
recurring seat use the new point too. `effectiveFrom` is always `next_trip`; there is no other value. All-or-nothing: if any of
those days is inside its 12-hour lock, the approval is refused with `409 COMMUTE_SCHEDULE_LOCKED`
(`fields.lockedFrom`, `fields.lockHours`) and nothing moves. After a reject she can ask again at once;
there is no cooldown.

#### `POST /pickup-requests/{pickupRequest}/accept-alternative` — active, profile complete

The passenger accepting the driver's counter-offer. Applied the same way as an approval, so it
answers `409 COMMUTE_SCHEDULE_LOCKED` inside the 12-hour lock too.

#### `POST /pickup-requests/{pickupRequest}/keep-current` — active, profile complete

"Keep my pickup": the passenger says no to the driver's counter-offer (BOOK-37). No body. The row
gets the final status `ALTERNATIVE_DECLINED`, leaves both open lists, nothing moves, and the driver
gets the push `pickup_change_alternative_declined` (`pickupRequestId`, `commuteId`, plus
`commuteGroupId` or `seatRequestId`). Answers the updated row. Refused with
`409 PICKUP_REQUEST_NOT_PENDING` unless the row is `SUGGESTED_ALTERNATIVE`. The 12-hour lock does
not apply, because nothing moves.

**Expiry** (BOOK-37, D-0049). Every pickup-change
row has `expiresAt`: the departure of the next morning it would change (her next confirmed seat, or
the day of a one-day seat request); `null` for a recurring seat request. A row still `PENDING` or
`SUGGESTED_ALTERNATIVE` at that time becomes **`EXPIRED`** (`expiredAt` set): her old point stays,
nothing moves, and both sides are told — the passenger `pickup_change_expired`, the driver
`pickup_change_expired_for_driver` (`pickupRequestId`, `commuteId`, `seatRequestId` when there is
one). Answering an expired row is `409 PICKUP_REQUEST_NOT_PENDING`. She can ask again for a later
trip. Show the driver's "Expired" card from `status: "EXPIRED"`.

#### `POST /commutes/{commute}/dropoff-preview` — active, profile complete

The same as `pickup-preview`, for a drop-off. **Request:** `lat`, `lng` (the drop-off), optional
`pickup {lat, lng}` (measured together, as the seat request will be) and `scheduledTripId`.
**Response:** `addedMinutes`, `addedKm`, `runTotalMinutes`, `maxDetourMinutes`, `pointMeters`,
`tier`, `extraMinutes`, `withinLimit`, `polyline`, `tripId`, `estimatedDropoffAt`, `estimatedDropoffLocal`.
`polyline` is the road from the driver's start through her points to his end (Google encoded), or `null` when Google
did not answer; draw it on the request screen instead of asking Google.
`addedMinutes` is by road when the server runs the Google engine; with the `straight_line` engine it
is a straight-line estimate.

---

## 4.9 Live trip

> The journey as it happens: starting, check-in, no-shows, wait timers, live position and completing the run.
>
> **Screens** 17 · 36 · 39 · 40 · 41 · 43 · 45 · **Shapes** the trip session, at the end of this chapter · **realtime: 6**

The driver drives the run; a passenger on it may watch. Both halves are in this section because
they are two sides of the same state.

#### `POST /trips/{trip}/start` — active, profile complete, driver only

"Start Today's Commute". Re-checks **everything**: account approved, licence valid, vehicle
approved and active, the day not cancelled. Each was true when the commute was published and may
have stopped being true since.

May be called **from the departure time** (`trip.start_window_minutes`, 0 since 2026-12-02; before it,
`TRIP_TOO_EARLY_TO_START`, 422, with `departureAt` and `windowMinutes` in `error.fields`) **and any time after it**.
A trip nobody booked is never chased or expired on its day: the driver may wait for requests and start at 18:20 a
trip set for 18:00. It closes quietly (`EXPIRED`) only once its date has passed. With a booked rider the
not-started ladder (reminder, warning, lateness, expiry at +20 min) is unchanged.

Returns the trip session (4.9) and opens a `pending` attendance row per confirmed seat.

#### `POST /trips/{trip}/status` — active, profile complete, driver only

**Request:** `status` — one of `EN_ROUTE`, `AT_PICKUP`, `IN_PROGRESS`.

🔴 **`AT_PICKUP` is "I've arrived" for ONE passenger, and the server checks it by GPS (TRIP-10).**
Send `{ status: "AT_PICKUP", bookingId, lat, lng }` — her booking on this run and where the car is
now. Beyond 150 m (`trip.arrival_radius_meters`, an admin setting) of **her** pickup it is refused
with **`409 NOT_AT_PICKUP`**, `error.fields.distanceMeters[0]` (how far the car still is) and
`radiusMeters[0]`: show "You're 320 m away", not a generic error. Accepted, it also **starts her
5-minute grace** — the same thing `POST /trips/{trip}/wait-timers` does (see below); there is no
separate step. Arriving for the next passenger at the same gate works while already `AT_PICKUP`.

The sequence: `PREPARING → EN_ROUTE ⇄ AT_PICKUP → IN_PROGRESS → COMPLETED`.

A multi-pickup morning **cycles between `EN_ROUTE` and `AT_PICKUP`** and becomes `IN_PROGRESS`
once, on the last leg — so `IN_PROGRESS → AT_PICKUP` is refused. `IN_PROGRESS` cannot be cancelled
either: once people are in the car the run finishes or becomes an emergency.

`TRIP_INVALID_TRANSITION` (409) carries `currentStatus` and `allowed[]` in `error.fields` —
**render those**, because a driver who taps the wrong button needs to be told what to do, not that
the transition was invalid.

#### `POST /trips/{trip}/complete` — active, profile complete, driver only

Closes the session, completes the bookings, updates the counters, and clears the live position.
**No money moves** — there is a two-hour delay before collection so a driver who tapped the wrong
name can notice (and Phase 8 is not built).

Normally from `IN_PROGRESS`. Also from `EN_ROUTE` or `AT_PICKUP` when **nobody is left to carry**:
every passenger is a no-show or already dropped off (an all-no-show run). Otherwise
`409 TRIP_INVALID_TRANSITION` with `currentStatus` and `allowed`.

🔴 **End drive leaves a rider still on board open** (D-25, "Their drop-off stays open"): her booking stays
`CONFIRMED` until she ends her trip early, or until `trip.open_dropoff_close_hours` (2) later, when the server drops
her off and completes it. Riders are dropped off automatically by GPS: when the car stays within
`trip.dropoff_geofence_meters` (150) of her drop-off for `trip.dropoff_dwell_seconds` (30) while she is on board,
the server records her drop-off as if the driver had tapped it.

#### `GET /driver/trips/{trip}/plan` — active, profile complete, driver only

Today's drive (D-21, D4.1): one read model the plan screen, the live sheet, the lock screen and the pushes share.
Cached by `planVersion`, which moves on any change (a booking, a skip, running late, an answer, a cash tick).

```json
{ "tripId": "…", "leg": "going", "leaveAt": "…", "leaveAtLocal": "2026-10-25 07:05:00", "leaveInMinutes": 15,
  "runningLateMinutes": 0, "traffic": "normal",
  "stops": [ { "kind": "start", "label": "Rehab Gate 10", "shortLabel": "Gate 10", "lat": 30.06, "lng": 31.49, "plannedAt": "…", "plannedLocal": "2026-10-25 07:05:00", "done": false, "riders": [] },
             { "kind": "pickup", "label": "Rehab Gate 2", "plannedLocal": "2026-10-25 07:15:00", "done": false,
               "riders": [ { "bookingId": "…", "firstName": "Sara", "commitment": "every_week", "attendance": "coming",
                             "seatsReserved": 1, "collectPiastres": 8500, "owedPiastres": 0, "owedFromDate": null } ] },
             { "kind": "end", "label": "Smart Village B6", "plannedLocal": "2026-10-25 07:55:00", "done": false, "riders": [] } ],
  "arriveByLocal": "2026-10-25 08:00:00",
  "collectPiastres": 34000, "seatsCollectPiastres": 25500, "keepPiastres": 28900, "feePiastres": 5100, "owedPiastres": 8500,
  "next": { "tripId": "…", "leg": "return", "leaveAtLocal": "2026-10-25 17:10:00", "riders": ["Laila"] },
  "googleMapsUrl": "https://www.google.com/maps/dir/?api=1&…&waypoints=…", "planVersion": 3 }
```

- `kind`: `start` · `pickup` · `dropoff` · `end`; stops at the same point are merged. `riders` only on pickups. `shortLabel`: the short name for the stop line and lock screen (4.9).
  `attendance` is `coming` or `no_answer`. A rider who can't come today is not in the plan, her seat leaves
  `collectPiastres`, and the times after her stop are recomputed (D-24).
- `collectPiastres` = seats + fee lines + owed rides; `keepPiastres` = his share of the seats + owed rides (the
  YuGo fee on an owed ride was counted on its own drive). Times include `runningLateMinutes`.
- `googleMapsUrl` is built from the stops in order. `traffic` is `normal` or `heavy`.
- `card` is the run's A-01 card (1.15, `tag` `BOOKED` · `LIVE` · …), worked out on each read, so TToday and TLive
  show the tag without the app computing one.
- `next.fromLabel` is where the next run of the day starts ("Way back · 5:10 PM · Laila · from Smart Village B6").
- `skipped[] {bookingId, firstName, label, lat, lng, plannedLocal}` are the riders who can't come on this run (they
  answered away or skipped it, or cancelled on the day): their stop is gone from `stops`, and this says whose it was
  (TCantCome, "Mall 2 · skipped", "Rana can't come today"). `plannedLocal` is their agreed pickup time, or `null`.

#### `GET /trips/{trip}/running-late-preview?minutes=5|10|15` · `POST /trips/{trip}/running-late` — driver only

Running late (D-23, P-27). The preview answers `{riders[] {bookingId, firstName, stopLabel, newPickupAt, newPickupLocal},
newArrivalAt, newArrivalLocal, lateByMinutes, countsAsLateDrive: true}` for the total after this call. `POST {minutes}`
(`Idempotency-Key`) adds the minutes, tells each rider not yet picked up (`driver_running_late`) and answers the same
shape. Calls add up to `trip.running_late_max_minutes` (30): past it `422 RUNNING_LATE_CAP` (`fields.maxMinutes`,
`fields.currentMinutes`). Allowed before start and until the last pickup, else `409 RUNNING_LATE_TOO_LATE`. However
many calls, it is **one** late drive on his record (`driver_late`, cause `late_declared`), replacing the automatic
one. Each rider may then cancel today for free; that cancel counts against him and charges the driver-late fee.

#### `POST /trips/{trip}/cash` — driver only

`{ "bookingId", "paid": true|false }` sets one cash tick (D-27); repeating it changes nothing. A rider who did not ride
(cancelled, no-show) gives `409 CASH_NOT_TICKABLE`. Ticking a ride he reported unpaid settles that report, and unticking
it reopens it. Answers the drive's
cash summary: `{tripId, collectedPiastres, expectedPiastres, keepPiastres, feePiastres, next, riders[] {bookingId,
firstName, expectedPiastres, owedPiastres, owedFromDate, cashStatus, ratedStars, unpaidReported, canReportUnpaid},
arrivedAtLocal, arrivalDeltaMinutes}` ("EGP 170 of 255 · You keep EGP 204"). **`GET /trips/{trip}/cash`** answers the
same shape without changing anything, for TDone and TDoneOwed after the app is reopened. `ratedStars` is the stars he
gave that rider for this ride (`null` until he rates), `unpaidReported` whether he reported it unpaid, and
`canReportUnpaid` whether he still may (the same rule the report runs). `arrivedAtLocal` is when the run reached its
end (the end stop, else the completion), and `arrivalDeltaMinutes` its difference from the promised arrival (negative =
early: "Arrived 7:54 AM · 6 min before 8:00 AM"); both `null` until it has arrived. Ticking
paid on a ride that carried owed rides marks them collected. Rider who did not pay: `POST /bookings/{booking}/unpaid-report` (4.7).
One-tap rating after the drive is `POST /bookings/{booking}/rating` with stars only (4.13).

#### `POST` / `DELETE /trips/{trip}/live-activity` — driver only

The driver's lock screen (A-05, D4.5), as for the passenger's (4.7), with the same request (`fcmToken` required on iOS).
Content: `{ phase, nextStop {label, shortLabel, etaMinutes, plannedLocal}, nextRiderFirstName, onBoard[], stops[] {label,
shortLabel, plannedLocal, done} }`. `shortLabel` is the stop's short name for the lock screen ("Gate 10", "Mall 2", "B6"):
the place part without its area, or the label itself when there is none. Every `stops[]` the driver reads carries it
(this content, `GET /driver/home` `nextRun.stops`, `GET /driver/trips/{trip}/plan`, `GET /trips/{trip}`), so the app
never trims a label. Ends when the drive completes.

#### `POST /trips/{trip}/cancel-active` — active, profile complete, driver only — "Cancel Active Trip"

`{ "reason": "breakdown" | "accident" | "emergency" | "other", "note"?: "..." }` — `reason` is a
**required category** (TRIP-22, since 2026-10-31; it was free text before), because the fee that
follows depends on it: breakdown, accident and emergency are treated differently from any other
reason. `note` is optional, up to 255 characters, in her own words. Stops a run that has **been started**
(v5 §123–125, TRIP-22): `PREPARING`, `EN_ROUTE`, `AT_PICKUP` or `IN_PROGRESS`. `200` with the day, plus a `meta` the confirmation screen needs:

```json
{ "data": { "status": "CANCELLED", "seatsTaken": 0 },
  "meta": { "endedEarly": 1, "cancelled": 2 } }
```

**This is a different endpoint from "cancel today" and the difference is not cosmetic.** That one
refuses once the car has moved. This one is the heaviest act a driver can take: it goes on her
reliability record at the largest weight in the ledger, and she can appeal it
(`POST /account/reliability/events/{event}/appeal`, 4.2). Put it behind its own confirmation, worded as
stopping the journey rather than cancelling a booking, and never behind the same button as
"cancel today".

**The two groups of passengers are handled differently, and your screens should say so:**

| | Booking becomes | What she is told | Where alternatives start |
|---|---|---|---|
| **Was in the car** (`meta.endedEarly`) | `ENDED_EARLY` | `active_trip_cancelled_aboard` | where the car stopped |
| **Never collected** (`meta.cancelled`) | `CANCELLED_BY_DRIVER` | `active_trip_cancelled` | her agreed pickup |

- A passenger who was aboard **keeps her attendance** (`PRESENT`/`LATE`): the part she rode still
  happened, and her booking is `ENDED_EARLY`, not cancelled. Do not show it as a cancellation.
- Nobody is charged a cancellation fee either way — the fee and the record fall on the driver.
- **What a passenger who was aboard pays** (PAY-24, PAY-25). Only after `breakdown`, `accident` or
  `emergency`, and only when the car had carried her **more than 25 %** of her own route (pickup →
  drop-off, measured from the car's last known position when it stopped): she pays that share of the
  fare by distance. Her booking then has `paymentStatus: PAID` (cash, settled at once) and
  `price.totalPiastres` **is** the reduced amount. In every other case (`other`, 25 % or less, or no
  known position) she pays nothing: `paymentStatus: WAIVED`, and `price.totalPiastres` stays the full
  seat price, so read `WAIVED` first and don't show the price as owed.
- Neither the reason nor the note is **ever** sent to passengers. Support reads them on the booking.
- Freed seats are offered to **nobody**: a seat on a run that has stopped is not a seat.
- A passenger the driver already marked as a no-show keeps `NO_SHOW` and is not counted in `meta`.
- `TRIP_NOT_STARTED` (409) if the run never began — cancel the day from the Manage sheet (`POST /commutes/{commute}/days/{date}/cancel`).
  `TRIP_NOT_CANCELLABLE` (409, with `error.fields.status`) if it is already finished or cancelled.
  Since 2026-11-11 a `PREPARING` run (Start tapped, nobody aboard) is accepted here, with the same
  rules as `EN_ROUTE` with nobody aboard.
- **There is no safe-stop picker and you should not build one** (v5 §129). The server reads where
  each passenger ended up from what the run already recorded. See
  `GET /bookings/{booking}/alternatives`.

#### `GET /trips/{trip}` — active, profile complete, driver or anybody on the run

The trip session (4.9). `TRIP_NOT_STARTED` (409) if the run has not begun — a real answer rather
than an empty session.

This read also has the drive (D-22): `stops[] {id, kind, bookingId, label, shortLabel, plannedLocal, etaLocal, done, doneAtLocal}`
(`doneAtLocal`: when the stop was reached, `null` until then; `driver_start` is done, at the start time, once the run
starts), `nextStop {id, label, shortLabel, kind, etaMinutes, etaLocal}` (`etaMinutes` is `null` until the car's first GPS point;
`etaLocal` is the planned time until then) and `graceEndsAt` · `graceEndsAtLocal` (the running wait timer's
end, "you can mark it at 7:20 AM"; `null` with none running), and `endingEarly[] {bookingId, firstName, nextSafeStop
{label, etaMinutes, lat, lng}, pricePiastres, navigateUrl}`: riders who got off early on this run while it is under way,
with the safe stop worked out when they asked (the same values as the `passenger_ended_early` push), so TEndEarly
survives the app being reopened. `nextSafeStop` and `navigateUrl` are `null` when there was none.

#### `GET /trips/{trip}/attendance` — active, profile complete, **driver only**

Who is aboard. Not offered to passengers: who was marked absent this morning is not something to
hand a fellow passenger.

#### `POST /trips/{trip}/check-in` — active, profile complete, driver only

**Request:** `bookingId`, `lat`, `lng` (both optional, both-or-neither).

"Sara arrived". **Decision D18: the driver confirms.** There is no field for the status — whether
this reads as `PRESENT` or `LATE` is decided by whether a wait timer was running, so the driver is
never asked to judge somebody's punctuality.

`lat`/`lng` are **corroboration only**. A confirmation that required a good GPS fix would fail in
a basement car park, and the driver would learn to check people in from the street to make it
work. Sending nothing is completely normal.

#### `POST /trips/{trip}/no-show` — active, profile complete, driver only

**Request:** `bookingId`.

Its own endpoint rather than a status flag, because it is a different act with a different
consequence: one puts somebody in a car, the other puts a mark on their record.

🔴 **Only after arrival and the grace (TRIP-11, TRIP-16).** The driver must first mark arrival at
her pickup (`POST /trips/{trip}/wait-timers`, within 150 m), and her 5 minutes must have ended. The
grace runs from the later of the arrival and her pickup time. Otherwise nothing changes and:

| Refusal | When |
|---|---|
| `409 NO_ARRIVAL_MARKED` | No arrival was marked for this booking. If GPS will not let the driver mark it, that goes to support or an incident, not a no-show. |
| `409 NO_SHOW_TOO_EARLY` | The grace is still running. `error.fields.expiresAt` is when it ends (the same as `expiresAt` on `GET /trips/{trip}/wait-timers`). |

**An unconfirmed passenger is NOT a no-show.** If the driver never taps anything, the row stays
`PENDING` at completion — her silence is not an absence, and nobody carries a mark for something
she did not do.

#### `POST /trips/{trip}/drop-off` — active, profile complete, driver only

**Request:** `bookingId`.

🔴 **One passenger set down while the run carries on** (Feature 03 v5). On a shared journey the
itinerary interleaves: somebody dropped at the start of the Mehwar is out of the car twenty minutes
before the driver reaches the last stop.

| | |
|---|---|
| **Her booking completes** | `COMPLETED`, immediately — which is what **enables her rating**. Before this she could not review a ride she had finished until the driver closed the whole run. |
| **The run does NOT end** | Other passengers stay `CONFIRMED` and the session stays `IN_PROGRESS`. Finishing is still `POST /trips/{trip}/complete`. |
| **Her stop leaves the live route** | `reachedAt` is set on her `PASSENGER_DROPOFF` stop, so `navigation-route` stops offering it. |
| **Idempotent** | A second tap answers `200` and changes nothing. |

Refused with `409 ATTENDANCE_NOT_CONFIRMABLE` for somebody who was never picked up —
`error.fields.currentStatus` says where she actually is. Setting down a `PENDING` row would be
recording a journey nobody said happened.

#### `POST /trips/{trip}/still-driving` — active, profile complete, driver only

🔴 **"I am still on the road."** Pushes back the moment the run would otherwise be closed for her
by 15 minutes, **as many times as she needs** — there is deliberately no limit, because a woman
stuck in Cairo traffic is not more suspicious the fourth time she says so.

Show it once the run is past its promised arrival, beside `complete`. Response carries
`stillDrivingCount` and the new `autoFinishCheckAt`. The run's session carries `autoFinishCheckAt`
(when to first ask, set when the run departs) and `expectedArrivalAt` (the arrival it counts from,
also set from departure, `null` before): the promised arrival on a Going day, and on a Return the
estimated arrival as it stood when the run set off (it stops moving once the run starts). Show the
dialog from `autoFinishCheckAt` in both directions.

> ⚠️ **It is a convenience, not a safeguard.** A run is only ever closed automatically when **nobody
> is aboard and nobody is still awaiting a decision**, so a driver who never taps this cannot have a
> journey with people in it ended underneath her. Closing a run with somebody aboard would cut her
> live location while she is moving; closing one with a `PENDING` row would freeze a decision nobody
> made.

#### `PATCH /trips/{trip}/receive-requests` — active, profile complete, driver only

`Receive Requests During Ride`, for **one morning**. Body: `{ "receiveRequests": true | false }`.
Answers `{ "tripId", "receivesRequestsDuringRide" }`.

⚠️ 🔴 **Nothing acts on this yet, and you should not build a screen that implies otherwise.** The
mid-journey seat request it governs — v5's "separate incoming active-ride requests expire in 3
minutes" — **is not built**. v5 leaves its hardest part open ("reachability depends on actual route
progress and predicted ETA"), and its own out-of-scope note asks for exactly what this is instead:
*"implement durable states/hooks, not speculative behavior."*

So why ship the toggle now? Because the default is **yes**, so every driver's stored answer already
matches the behaviour she gets today — nothing can be wrong. The only answer that could ever be
broken is "no", and a "no" first collected on the day the feature launches would mean the first
mid-journey request reaching a driver who had already refused them in an earlier version of the app.

| | |
|---|---|
| Default | **`true`** on every day, as v5 specifies. |
| Scope | **This day only.** Tomorrow is a separate answer — whether she can take another passenger depends on who is aboard this morning and how late she is. |
| Where to read it | **`receivesRequestsDuringRide`** on `GET /driver/commute-occurrences/{trip}/navigation-route`, which is where v5 §9 puts the toggle ("accessible without interrupting navigation"). |
| When it is refused | `409` with `error.fields.tripStatus` on a day that is `COMPLETED` or `CANCELLED` — a toggle on a finished morning changes nothing. `404` for a day that is not hers. |

> 🔒 It is **not** on the trip shape inside a booking, and that is deliberate: whether a driver is
> willing to be interrupted is an operational setting of hers, and no passenger screen has any use
> for it.

⚠️ v5 proposes this at `/driver/commutes/{id}/receive-requests`, where `{id}` is an occurrence.
Occurrences are `/trips/{trip}` throughout this API, as `start`, `complete` and `still-driving`
already are.

#### `GET /bookings/{booking}/end-early-preview` — active, profile complete, **passenger only**

Before "End the trip early" (P-25): `{ nextSafeStop {label, lat, lng, etaMinutes}, pricePiastres, amountToPayPiastres }`.
`nextSafeStop` is the nearest staff-curated safe stop within `trip.safe_stop_max_meters` (1500) ahead of the car on the
route, else the next trip stop; `null` when nothing is known. "Get off near Ring Road · Exit 12 · You pay Nour EGP 85
cash". `409 BOOKING_NOT_CANCELLABLE` on a booking that is not `CONFIRMED`.

#### `POST /bookings/{booking}/end-early` — active, profile complete, **passenger only**

🔴 **The safety exit.** She is in the car and wants out before her drop-off.

**Request:** `reason` — **optional**, and keep it optional in your UI. A woman who wants out of a
car is not somebody to put a form in front of.

| | |
|---|---|
| **No driver confirmation** | By design. A flow needing the driver's agreement would need it from the person she may be getting away from. |
| **Her booking becomes `ENDED_EARLY`** | A **new status**. Not `COMPLETED` (which would say she was carried where she agreed, and decides what she is charged) and not cancelled (which would say she never travelled, and lands on the cancellation history a future driver reads). |
| **Full fare** | She chose to get out, so she pays the whole seat (PAY-27) and the booking is `PAID` at once; `cancellationFeePiastres` is `0`. |
| **Location access ends at once** | `GET /trips/{trip}/location` answers `404` for her from that moment, and any live-share link she sent a friend is revoked. For most commutes where the car goes next is the driver's street. |
| **She can still rate it** | She travelled part of the way, and this is the review it matters most to allow. |
| **The driver is told** | `passenger_ended_early` — **without the reason.** It may be about her. It carries the next safe stop and the price (D-26). |

Before she has been picked up this is the wrong call and answers
`409 ATTENDANCE_NOT_CONFIRMABLE`: use `PATCH /bookings/{booking}/cancel`. v5 is explicit —
"passenger pre-pickup cancel anytime; after pickup end early". The driver calling it gets `404`:
putting somebody out of her car is Cancel Active Trip, with a reason and a safe stop.

#### `POST /bookings/{booking}/early-drop` — active, profile complete, **passenger only**

"Did you ask to get off here?" (TRIP-20, PAY-28). When the **driver** sets her down more than **1 km**
before her agreed drop-off (measured from where the car is), her booking's `earlyDrop.askedAt` is set
and she gets an `early_drop_check` notification with the distance. Ask her, then send
`{ "askedToGetOff": true|false }` — once.

- `true` → nothing changes: the full fare stands.
- `false` → she pays nothing (the fare comes back as a **credit on her next ride**), the driver pays
  her whole seat, and a `dropped_early` report opens for staff to check the GPS. He can appeal with
  proof within 48 hours.

`409 EARLY_DROP_NOT_ASKED` when there is no question on this booking or she already answered. If she
never answers, nothing happens yet (that rule is still being decided).

Every booking also carries `feeLinePiastres` / `feeLineReason` (PAY-16): her unpaid fees riding on
this ride as a separate line the driver collects. The whole balance sits on **her next confirmed ride
that has not left**; it moves when a fee is added or paid, and when a booking is made or cancelled — or, negative, a credit she is discounted — and
`earlyDrop { askedAt, distanceMeters, answer }`.

#### `POST /bookings/{booking}/exit-without-fee` — active, profile complete, **passenger only**

🔴 **The driver never came.** She gives up on the morning, and it costs her nothing.

She could always cancel. What that cost her was a cancellation fee, a line in the cancellation
history a future driver reads, and a mark on her reliability record — **for a morning somebody else
ruined**. This moves all three to the driver.

| | |
|---|---|
| **Her booking becomes `EXITED_DUE_TO_DRIVER_DELAY`** | A **new status**. Not `CANCELLED_BY_PASSENGER` (charges her, and reads as her decision for ever) and not `CANCELLED_BY_DRIVER` (reports a cancellation that never happened — the driver was *late*, which is a different failure with its own record). |
| **No fee for her** | `cancellationFeePiastres` is `0`. The **driver** pays 25 % of her seat (PAY-29) — half of it instead if the morning then expires as a no-show (PAY-26). |
| **Nothing on her record** | The reliability event lands on the **driver** (`driver_late_caused_exit`). |
| **The driver is told, WITH the reason** | `passenger_exited_driver_delay`. Unlike `passenger_ended_early`, where the reason is withheld because it may be about her, this one *is* about her driving — and a driver told she lost somebody without being told why cannot act on it. |
| **Her stops leave the driver's route** | Attendance becomes `CANCELLED` with `bookingStatus: EXITED_DUE_TO_DRIVER_DELAY`, the next `navigation-route` read drops her stops, and Call moves to the next passenger. |
| **Not once she is aboard** | After a check-in or a no-show, `driverDelay` is `null` and this answers `409 BOOKING_NOT_CANCELLABLE`. |
| `reason` in the body | Optional. The server records its own finding regardless. |

🔒 **When she is entitled is the server's finding, never a claim you can make.** There is no
`delayed: true` — a flag like that would be a free cancellation for the asking, paid for by a driver
who was on time. Three conditions (D-0020, 2026-10-28):

| `driverDelay` on the booking | Means |
|---|---|
| `not_started` | **5 minutes** after departure and the run has not begun. Nothing happens automatically; it only becomes *her* option, and she is free to keep waiting. |
| `late_for_pickup` | The run has begun but the driver has not arrived for her **5 minutes after her pickup time** (`nextJourney.pickup.at`). |
| `passed_your_stop` | The car has already reached a stop **beyond hers**. This is the one that means stop waiting. |
| `null` | Not entitled — **do not show the button.** |

Read `driverDelay` off `GET /bookings/{booking}`; it is computed per request, never stored, because
it is true only for as long as it is true. Calling too early answers
**`409`** with `error.fields.driverDelay: ["NOT_DELAYED"]` — send her to `PATCH /bookings/{booking}/cancel`
instead, because at that moment nobody has let her down.

#### `GET /bookings/{booking}/alternatives` — active, profile complete, **passenger only**

🔴 **"Find another commute"** (v5 §126–128, §441). What she could still catch, after a morning was
taken away from her. No request body — the server works out the question from her booking.

**It books nothing.** Not a seat, not a request, not a hold. The payload is the ordinary search's
result cards (same shape as `GET /search/commutes`, 4.5), so asking for a seat on one is the
ordinary `POST /commutes/{commute}/seat-requests` with the ordinary driver approval. v5 says this
twice, and it is a product rule, not an implementation detail: a woman whose ride just collapsed is
the last person who should discover she has been committed to a stranger's car on her behalf.

**The whole point is that she does not retype a journey while standing at a roadside**, so
`meta.origin` tells you where the server searched from and on what authority. The caption over the
list depends on it:

| `meta.origin.kind` | What happened | Suggested caption |
|---|---|---|
| `AGREED_PICKUP` | She was never collected; she is where she always stands | "Other commutes from your usual stop" |
| `WHERE_THE_CAR_STOPPED` | She was aboard and the car reported its position | "Other commutes from here" |
| `LAST_STOP_REACHED` | She was aboard; the position had expired, so this is the furthest stop the run reached | "Other commutes from near here" |
| `AGREED_PICKUP_UNVERIFIED` | She was aboard and **nothing recorded where the car got to** | "Other commutes from your usual stop" — and offer her the map, because this one is a guess |

```json
{ "meta": { "origin": { "lat": 30.0624, "lng": 31.3614,
                        "label": "Ring Road, Rehab exit", "kind": "AGREED_PICKUP" },
            "matched": 3 } }
```

- **Readable while her booking is still `CONFIRMED`**, which v5 §241 asks for in those words: she
  has to see what else runs before she gives up a seat on a driver who has not come. So this pairs
  with `exit-without-fee` above — show the list first, let her exit second.
- Also readable on `CANCELLED_BY_DRIVER`, `ENDED_EARLY` and `EXITED_DUE_TO_DRIVER_DELAY`.
  `COMPLETED` answers `404`: a finished journey needs no alternative.
- Only commutes with **free seats** come back, and each card carries the **car** (v5 §444) — she is
  choosing between strangers' cars at a roadside and needs to know which one to look for.
- `matched: 0` with `data: []` is a normal answer, not an error. **Rafeeq does not dispatch**: the
  search only returns days that have not departed, so for a run stopped at 08:20 the honest answer
  is often tomorrow. Offer to save a demand (`POST /commute-demands`, 4.5), exactly as the ordinary
  empty search does.
- `404` for the driver too. The list of cars her passenger is being offered is not the driver's to
  read.
- `404` if the booking has no agreed drop-off recorded. Where she was going is the one thing that
  cannot be inferred, and a search without it would rank every car heading vaguely her way.

⚠️ **Do not build a "where are you?" step.** v5 §129 forbids a safe-stop picker, and a form asking
her position is that picker with a different label. If `kind` is `AGREED_PICKUP_UNVERIFIED`, offer
the map as a *choice*, never as a required field.

⚠️ **The other half of v5 §241 already exists**: if she finds an alternative commute she can switch
into it with no fee while this booking is still confirmed — `POST /seat-offers/{offer}/accept` with
`switchReason: driver_delay` (4.7). This endpoint is for the woman who has **no** alternative to
switch to, and who until now paid to walk away.

⚠️ **What is NOT implemented, and why it matters to your copy:** v5 words the second condition as
"missed agreed pickup". Nothing in this system stores an agreed pickup *time* — a booking carries an
agreed *place*, and the only time attached to it is the routing provider's ETA, which is recomputed
whenever the stops change. Calling that estimate a commitment would mean telling a driver she broke
a promise she never made. So the server asks the question the data can answer honestly: has the car
driven past her? Do not write copy that implies a promised pickup time exists.

#### When the driver never sets off — the ladder you will see push notifications from

No endpoint. This is a server-side sweep, every minute, over mornings that should have left and have
not (Feature 03 v5 §240). It matters to you because **three new notification types** arrive from it
and because a trip can now reach a status you have not handled.

| After departure | What happens | Who hears |
|---|---|---|
| **+1 min** | `commute_not_started_reminder` | **Driver.** Worded as a reminder, not a warning — the commonest reason a run has not started is that she is already driving and has not tapped it. |
| **+5 min** | `commute_not_started_warning` | **Each passenger holding a seat.** |
| **+10 min** | A violation is stamped on the day for ops escalation, and `DRIVER_LATE` goes on the driver's reliability record (once per morning somebody booked). | Each confirmed passenger: `commute_still_not_started` (since 2026-10-31). |
| **+20 min** | The day becomes **`EXPIRED`** and every seat on it ends. | `commute_day_expired` to each passenger. |

Each rung fires **once**, however many times the sweep runs.

**What expiry does to a booking:** status becomes **`EXITED_DUE_TO_DRIVER_DELAY`** with
`cancelledReason: "trip_expired"`, `cancellationFeePiastres: 0`, and her attendance becomes
**`DRIVER_NO_SHOW`**. It is the same status as the manual exit above, deliberately: the consequences
have to be identical, and one status is how two paths stay identical instead of drifting.

🔴 **Starting late does not expire anything.** v5: *"if started at +12m, remains IN_PROGRESS"*. The
sweep only looks at days that never started, and a violation already stamped is never cleared.

⚠️ **Do not show the +5 warning as permission to leave.** It says only that the driver has not set
off. Whether leaving is free is `driverDelay` on her booking, and the two become true at different
moments.

> 🔴 **A morning nobody had booked costs the driver nothing.** The reliability cost is recorded per
> passenger left waiting, not per late day — so a driver who skips an empty Thursday gets the day
> written off and nothing on her record. Whether she was late at all is measured separately, by her
> on-time rate.

#### Attendance fields (from check-in, no-show, dispute and the list)

| Field | Meaning |
|---|---|
| `bookingId` | Which seat. |
| `status` | `PENDING` (nobody recorded it) · `PRESENT` · `LATE` · `PASSENGER_NO_SHOW` · `DRIVER_NO_SHOW` · `CANCELLED`. |
| `bookingStatus` | The booking's status, on `GET /trips/{trip}/attendance`. `EXITED_DUE_TO_DRIVER_DELAY` with `CANCELLED` means she left because the driver was late. `ENDED_EARLY` with `PRESENT` and `checkedOutAt` means she got out mid-run. |
| `travelled` | Whether this counts as having travelled — what Phase 8 will collect on. Sent rather than inferred so you do not hard-code which values count. |
| `checkedInAt` / `checkedOutAt` | Boarding, and the end of the journey (set for everybody at once on completion). |
| `confirmedBy` | `driver` under D18. Sent rather than assumed, so an old record still says which method produced it once a second one exists. |
| `confirmedAt` | **When the decision was made. The 24-hour dispute window runs from here, not from the end of the trip.** |
| `gpsCorroborated` | Whether the driver's position **agreed** with the meeting point — not whether a reading was supplied. |
| `gpsConfidence` | `0.00`–`1.00`, or `null` when no reading was taken. `0.00` means we measured and it disagrees, which is a different fact from no reading at all. |
| `disputedAt` / `disputeReason` | Set when the passenger contested it. The status does **not** change — a dispute records that a record is contested and holds the money. |
| `disputeResolution` | `upheld` · `overturned` · `refunded`, once a reviewer decides. `null` while open. Staff decide no-show disputes on the dashboard's Payments page; the passenger reads the decision in `noShow` on her booking (4.7). |
| `person` | The passenger (5.1), on the driver's list. |
| `passengerUserId` | 🔒 Her user id, **only once her booking's journey is over** (the same rule as `otherPartyUserId` on the booking); `null` before. For the driver's trip summary: Block and Report. |

**`PRESENT`, `LATE` and the no-show statuses are final.** The driver cannot change her mind — a
passenger charged on Monday must not become absent on Friday, or the dispute window would protect
nothing. A mistake is corrected by the passenger disputing and a reviewer overturning.

#### `POST /trips/{trip}/wait-timers` — active, profile complete, driver only

**"I've arrived" for one passenger** (TRIP-10, TRIP-11). **Request:** `bookingId`, `lat`, `lng` —
where the car is now. `lat` / `lng` can be left out together (the tap from the notification or the
Live Activity): the server then uses the last point the phone sent to `POST /trips/{trip}/location`
if it is under 2 minutes old, and checks it the same way. Without one: `409 NO_RECENT_LOCATION`. There is no `graceSeconds` field: how long the platform asks a driver to wait
is policy, not something the app decides.

- 🔴 **Refused with `409 NOT_AT_PICKUP`** unless the car is within 150 m of **this passenger's**
  pickup; `error.fields.distanceMeters[0]` says how far it still is. The grace starts here and the
  lateness and no-show fees start from the grace, so the server — not the app — decides "arrived".
- **Her 5 minutes start from the later of the arrival and her pickup time.** A driver who arrives
  early sees `graceStartsAt` in the future and the countdown waits for it.
- Moves the run to `AT_PICKUP` when it is `EN_ROUTE` (the same as `POST /trips/{trip}/status`
  with `AT_PICKUP`, which answers with the run instead of the timer).
- 🛑 **There is no "+2 min" any more** (TRIP-11, decision B7): `POST .../wait-timers/{timer}/extend`
  was removed on 2026-10-31. Every passenger gets the same grace. Remove the button.

#### `GET /trips/{trip}/wait-timers` — active, profile complete, driver only

Finished timers included: a run where the driver waited nine minutes for one person and left
another after ninety seconds is a run somebody may ask about.

| Field | Meaning |
|---|---|
| `startedAt` | When the row was written (the arrival). |
| `arrivedAt` / `arrivalDistanceMeters` | "I've arrived", as the server checked it: when, and how far from her pickup the car was. |
| `arrivalSource` | How the arrival was recorded: `gps` (the car entered her pickup geofence, `trip.pickup_geofence_meters`, 150 m) or `tap` ("Arrived 7:14 AM · by GPS"). `null` on timers from before 2026-12-05. |
| `graceStartsAt` | When her five minutes began: the later of the arrival and her pickup time. |
| `expiresAt` | `graceStartsAt` + the grace. Count down to this. |
| `remainingSeconds` | The server's answer now. **Negative once expired** — the screen keeps showing the timer with "grace ended", and how long ago it ended is what the driver decides on. |
| `graceSeconds` | What was promised, **frozen on the row** when the timer started. A dispute about this morning is settled against the promise in force this morning, not against a number changed later. |
| `hasExpired` / `isRunning` | A timer that was answered is not running whatever the clock says. |
| `outcome` | `null` while running, then `arrived` · `no_show` · `driver_left`. |

**There is no endpoint that stops a timer.** "She's here — continue" is the check-in and "Mark
no-show & depart" is the no-show; both close it in the same call.

🔴 **`no_show` and `driver_left` are different on purpose.** A driver may always depart, but
leaving after ninety seconds of a five-minute grace is a different morning from leaving after the
grace ran out. **The outcome is decided by the clock, not by anything the app sends.**

#### `POST /trips/{trip}/wait-timers/{booking}/extend` — active, profile complete, driver only

"Wait 2 more min" (D-22): adds `trip.wait_extend_seconds` (120) to the running wait, **once per rider per pickup**;
a second try gives `409 WAIT_ALREADY_EXTENDED` (`fields.expiresAt`). The no-show stays refused until the extended wait
ends. Answers the timer, which now carries `extendedSeconds` and `canExtend`. `409 NO_ARRIVAL_MARKED` with no running
wait.

#### `POST /trips/{trip}/location` — active, profile complete, driver only

**Request:** `points[]` (1–60), each `{lat, lng, recordedAt, accuracyMeters, speedKmh, heading}`.
`heading` is optional, degrees 0–360 from north (the phone's bearing), so the passenger's car icon points
the right way. Send every **3–5 s** while driving to a pickup and every **10 s** otherwise; the server
accepts any rate.

An **array**, because a phone that loses signal buffers and sends the backlog. `recordedAt` is the
**device's** clock — that is what makes six buffered points describe six real moments.

| Response field | Meaning |
|---|---|
| `accepted` | How many were kept. |
| `rejected` | How many were dropped as implausible. **Log this** — the usual cause is a wrong device clock, and the driver will never notice. |
| `rejectedReason` | `"CLOCK_SKEW"` when **every** point in the batch was dropped because its `recordedAt` is in the future or from before the run could have begun: tell the driver his phone's clock is wrong. `null` otherwise. |

**Arrival by GPS (M4):** a point within `trip.pickup_geofence_meters` (150 m, capped at the tap's arrival radius)
of a confirmed rider's pickup, with no wait timer yet on this run, marks the driver arrived and starts her wait timer,
exactly as the "I've arrived" tap does (she is told the driver arrived). A tap after that returns the same timer
instead of `409`; two taps still answer `409 WAIT_TIMER_ALREADY_RUNNING`.

Points are dropped, not refused, when they are from the future (beyond a 2-minute skew), from
before the run could have begun, or the phone's accuracy figure is hopeless (over 500m). A batch
of six with one bad point delivers five.

Sending the same point again changes nothing. A point is identified by its `recordedAt` (to the
second) within the run: a repeat is counted in `accepted`, so drop it from your buffer, but it adds
no trail row and sends no `location.updated`.

#### `GET /trips/{trip}/location` — active, profile complete, driver or a **live** booking

| Field | Meaning |
|---|---|
| `position` | `{lat, lng, recordedAt, accuracyMeters, speedKmh, heading}`, or **`null` when the run has gone quiet**. `heading` is `null` when the driver's app didn't send one. |
| `lastLocationAt` | When the last reading arrived, whether or not a position is still current. **This is how you know your map is stale rather than that the car has stopped.** |
| `isUnderway` | Whether the run is out on the road. |
| `pickupEtaAt` | **Passenger with a confirmed seat, before her pickup:** when the car should reach her. The same number the driver sees as `etaAt` on her stop in `navigation-route`, and as `nextJourney.live.pickupEtaAt` on `/home`. Null for the driver, before the start, once he marked arrival, and after she boarded. |
| `carToPickupPolyline` | Encoded road from the car to her pickup, **only while her pickup is the next stop** and a position is current. Null otherwise: draw it yourself or not at all. |
| `stopsBeforeYou` | **Passenger with a confirmed seat:** how many pickups and drop-offs the car still makes before hers. `0` when she is next and after the arrival tap. A count only. Null for the driver, before the start and after she boarded. Same value as `nextJourney.live.stopsBeforeYou`. |
| `graceStartsAt`, `graceEndsAt` | **Passenger:** her 5-minute grace (TRIP-11), from the later of the driver's GPS arrival and her agreed pickup time. Set while the driver has arrived for her and nothing is recorded yet; `null` otherwise. Count down to `graceEndsAt`; it is the driver's `expiresAt`. |

A late batch never moves the car back: when no point in a batch is newer than the newest one
already received, the points join the trail but `position` and `lastLocationAt` stay as they were,
and no `location.updated` is sent. This holds when two requests for the same run arrive at the same
instant. A batch that does move the car sends **one** `location.updated`, carrying its newest point.
One response is one moment: `carToPickupPolyline` starts at the returned `position`, and
`pickupEtaAt` is counted from `position.recordedAt`, not from when you asked. Both move with every
new position. The road underneath is fetched once and trimmed as the car advances; it is fetched
again only when the next stop changes, when the car is more than 75 m off it on two readings in a
row, or when it is 5 minutes old. Durations are **without live traffic**.

`position.recordedAt` and `lastLocationAt` are the **phone's** time of the fix. `position` becomes
`null` 5 minutes after the last fix; `lastLocationAt` stays, so "Last seen 7 min ago" is
`now − lastLocationAt`.

🔒 Narrower than reading the trip itself: a **cancelled or completed** booking cannot read the
position. Someone who has finished their journey has no reason to keep watching the car, and where
it goes next is the driver's home.

This is the **fallback** for the WebSocket in section 6 — a phone on a bad connection at a bus
stop is exactly what a live map is for and exactly where a socket fails to open.

---


#### The trip-session shape

| Field | Meaning |
|---|---|
| `id` | **Use this as the WebSocket channel id** (section 6), not the trip id. |
| `tripId` | |
| `status` | `PREPARING` · `EN_ROUTE` · `AT_PICKUP` · `IN_PROGRESS` · `COMPLETED` · `CANCELLED` · `EMERGENCY`. |
| `startedAt` | When the driver tapped "start" — **not** when the car moved. |
| `departedAt` | When the car actually set off (first entry into `IN_PROGRESS`). `null` before that. This is what the on-time rate is measured from. |
| `completedAt` | |
| `durationSeconds` | Measured from `departedAt`, not from `startedAt`. |
| `distanceTravelledMeters` | `null` until there are GPS points to measure it from. **Not** the route's planned distance — that would present a figure we did not observe as one we did. |
| `isUnderway` | Stated rather than left for you to infer which statuses count. |
| `lastLocationAt` | When the last GPS reading arrived. **A client showing a live map needs this** — without it you draw a car that stopped reporting twenty minutes ago as though it were still there. |
| `deviationDetectedAt` | **Screen 39.** When the run FIRST went off its published route. `null` on the overwhelming majority of runs — this is an exception report, not a measurement, so do not render "0 m off route" on a normal morning. Checked only while the run is `IN_PROGRESS`: on the way to collect people, being off the direct line is the job. |
| `deviationDistanceMeters` | The FURTHEST it got, not where it is now. Together with the moment above, that is when it started and how far it went. `null` when there was no deviation. |
| `trip` | The scheduled trip, when loaded. |

🔒 **No GPS trail.** A passenger needs the car's position now, not the history of where it has
been.

---

## 4.10 Groups

> The standing group a recurring booking creates — its members, attendance and planned absences.
>
> **Screens** 20 · **Shapes** `person` in 5

#### `GET /groups` — active, profile complete, paginated · `GET /groups/{group}` — active, profile complete

🔒 Reachable only by a member of that group, 404 otherwise. A member list is a set of real first
names, trust levels and the days each person reliably travels — which is also when they are not at
home. There is no access level at which somebody outside the group can read it.

| Field | Meaning |
|---|---|
| `name` | The group's name. |
| `status` | `ACTIVE` · `PAUSED` · `DISBANDED`. |
| `minCommitmentDaysPerWeek` | What this group expects of a recurring member. |
| `onTimePct` | Computed from completed trips. `0` until there are any. |
| `ridesTogetherCount` | How many mornings this group has actually shared. Show this rather than "founded 3 weeks ago". |
| `seatsOpenNextTrip` | Seats free on the next day. |
| `memberCount` | Including the driver. |
| `commute` | The commute it belongs to. |
| `members[]` | See below. |

#### `GET /groups/{group}/members` — active, profile complete, paginated

| Field | Meaning |
|---|---|
| `role` | `driver` · `every_week` · `one_ride`. |
| `status` | `active` · `notice_given` · `left` · `removed`. |
| `committedDaysMask` | Which days this member travels. |
| `joinedAt` / `leftAt` | |
| `leavesOn` | Her last ride with the group, while `NOTICE_GIVEN` (she chose it when leaving); `null` otherwise. |
| `person` | See 5.1. |

#### `GET /groups/{group}/leave-preview` — active, profile complete

Stop riding (P-30, P6.2). Optional `?lastRideDate=YYYY-MM-DD`. → `{ ridesLeft: [dates], lastRideDate, feePiastres }`:
`ridesLeft` are her upcoming ride dates with this driver (this direction and its linked way back), for "Sun 18 · Tue 20 ·
Thu 22"; `feePiastres` is what leaving after `lastRideDate` costs (no date: leaving before her next ride). It is `0`
when the first ride she gives up is at least 12 h away (`fees.late_cancel_hours`); under that, the existing late-cancel
rules price **that one ride** (the same figure as its `cancel-preview`). `422 LAST_RIDE_DATE_INVALID` when the date
isn't one of `ridesLeft`.

#### `POST /groups/{group}/leave` — active, profile complete

**Request:** `reasonCode` (`times_changed` · `moved` · `found_another` · `the_ride` · `other`, required) and optional
`lastRideDate` (one of `ridesLeft`). Her rides up to `lastRideDate` stay; every later one, on both directions, is
cancelled at once (`cancelledReason: left_group`), free unless the first one is under 12 h away (late-cancel rules on
that ride only). Each freed weekday is offered as a weekly seat to everyone waiting (P-19). → the membership:
`NOTICE_GIVEN` with `leavesOn = lastRideDate` while she still has rides, `LEFT` when she keeps none; the daily
`memberships:roll-forward` moves `NOTICE_GIVEN` to `LEFT` after her last ride.

🔒 `reasonCode` is stored for YuGo staff only. The driver is never told why, and gets no push: he sees the seat free.

| Refusal | When |
|---|---|
| `422 LAST_RIDE_DATE_INVALID` | `lastRideDate` isn't one of her rides (`fields.ridesLeft`). |
| `409 GROUP_NOTICE_ALREADY_GIVEN` | She is already leaving (`fields.leavesOn`). |
| `403 GROUP_DRIVER_CANNOT_LEAVE` | The driver; he pauses or deletes the trip. |

#### `GET` / `POST` / `DELETE /groups/{group}/absences/{absence}` — active, profile complete, paginated

Planned absence — "I'm away next week".

**TRIPS-22:** `GET /groups/{group}` carries **`maxPauseDays`** (31, an admin setting): the longest
pause with an end date; longer means leaving `toDate` out (no end date). After pausing, her seat
request reads `status: "WAITLISTED"` with **`pausedAt`** and **`pausedUntil`** (`YYYY-MM-DD`, the
last day of the pause, or `null` = no end date) — "Paused until {date}". **A future-dated pause
releases the seats at once**: every booked day from `fromDate` on is cancelled the moment she pauses
(seat to the waiting list); days before `fromDate` stay hers.

🔴 **This is the passenger PAUSE now** (R-7, BOOK-32, decision C5): up to a month, **or with no end
date**. Her seat **always** goes back to the waiting list for those days, and she joins that waiting
list herself — paused until the pause ends, then offered a seat like everybody else waiting. **There is
no guaranteed return**; say so on the screen. Calling the pause off puts her back in the queue as an
ordinary waiting member; it does not return the seats.

**POST request:** `fromDate`, `toDate` (optional — leave it out for no end date), `reason`.

| Field | Meaning |
|---|---|
| `fromDate` / `toDate` | Inclusive. `toDate` is `null` for a pause with no end date. |
| `releasesSeat` | Always `true`. Sending `false` is ignored. |
| `person` | See 5.1. |

`GROUP_ABSENCE_OVERLAPS` (409) and `GROUP_ABSENCE_TOO_LONG` (422).

---

## 4.11 Home aggregates

> The two screens the app opens on. One call each, so a cold start is not six requests.
>
> **Screens** 9 · 23 · **Shapes** —

Both are **one call each** and **not paginated** — see 1.3 for why.

#### `GET /home` — signed-in

Screen 9. Signed in and nothing more, deliberately: this screen TELLS a person what is still
missing, so gating it behind a complete profile would hide the instructions behind the requirement
they explain.

| Field | Meaning |
|---|---|
| `greetingName` | Their public first name. |
| `unreadNotifications` | The bell badge: the same number as `GET /notifications` → `meta.unreadCount`, so Home is one request. |
| `upNext` | **The one card Home shows under UP NEXT (A-02)**, or `null` when nothing waits: `{label, seeAllCount, homeCard}`. `label` is `today` when the card is a ride today or live, else `up_next`. `seeAllCount` is how many cards the See all list has (the shown one included). `homeCard` is `{kind, id, card, title, stack}`: `kind` `booking` · `seat_request` · `seat_offer` · `demand` · `change_proposal` (`id` the proposal: a time change waiting for her answer, card reason `time_change`; `title {driverFirstName, effectiveFrom, answerBy}`) · `unpaid_entry` (`id` the unpaid ride, card reason `unpaid_reported`, `NEEDS_YOU` until she disputes; `title {driverFirstName, bookingId, amountPiastres, settleDate}`); `card` is 1.15's; `title` is `{driverFirstName, commitment, dateLocal, pickupLocal, pickupLabel, daysMask, direction, pickupEtaAt, alternativesCount, waitedMinutes, pausedFrom}` (`{originLabel, destinationLabel}` on a `demand`). `daysMask` is her booked or asked weekdays (`null` on one ride); `direction` `going` · `return`; `pickupEtaAt` the live pickup ETA (ISO, `null` unless live); on a booking `alternativesCount` is how many rides `GET /bookings/{booking}/alternatives` lists for her once it ended (the same list; `nextJourney.alternatives[]` shows its first two) ("No charge · 2 other rides"), `waitedMinutes` the driver's wait on a no-show and `pausedFrom` (`YYYY-MM-DD`) the first day of the driver's pause; all `null` on requests and offers; a seat offer's `title` also carries `seatRequestId`, the request behind it (Leave the list); `stack` (P-20) is `null` unless two or more requests or offers are open: `{avatars[] {firstName, badge: accepted · needs_you · null}, counts {needsYou, waiting, accepted}, top}` (`top` is that card), so the stacked card needs no list call. Order: a ride today or live → something that needs you → an answer not yet seen → the next booked ride → a waiting request → a watched route. |
| `needsYouCount` | How many of her cards are `NEEDS_YOU`. |
| `suspension` | `null` unless the account is on hold; then the same object as `GET /auth/me` → `user.suspension`, with **`activeTripId`**. A banned member (`permanent: true`) reaches Home only while a run of hers is under way: `activeTripId` is that trip, the Live trip keeps working, and once it ends Home answers `403 ACCOUNT_SUSPENDED` and the app opens the hold screen. Also on `GET /driver/home`. |
| `ratingPrompt` | `null`, or `{bookingId, tripId, driverName, tripDate, pickupLocal, pickupLabel, reason, unusualKind}` (owner decision 2026-11-16). `pickupLocal` is her agreed pickup on that day, commute wall clock, `HH:mm`; `pickupLabel` her meeting point's label or `null`. `unusualKind` (only with `reason: unusual`, otherwise `null`): `dispute` · `report` · `late` · `ended_early`, the first that applies in that order. `reason`: `first_ride` (her first finished ride with that driver), `weekly` (at most once a week per driver, counted from the last prompt, dismissal or rating with that driver; a rating counts from the departure of the ride she rated, not the moment she pressed submit. A booked next commute never holds it back), `unusual` (the driver was more than 5 minutes late at her pickup, she left early, or a dispute or report was opened; asked at once). It stays until she rates that booking or calls **`POST /bookings/{booking}/rating-prompt/dismiss`** → `{dismissed: true}`; a dismissed booking never comes back. |
| `nextJourney` | The journey the card is about, or **`null`** (F3P-01). Contains the full booking (4.7) plus **`card`** (1.15, identical to `upNext.homeCard.card` when that card is this ride, to the booking detail's and to its Activity target's), `originLabel`, `destinationLabel`, `departureAt`, `departureLocal`, `departsInMinutes`, `isToday`, `attendance`, `noShow` (the same object and rules as on the booking, 4.7: `null` unless the driver marked her a no-show), `isOneRide`, `driver` (5.1), `vehicle`, and the state fields below. **Which journey**, the first that exists: ① the one **happening now** (run started, or departure passed and the driver has not started — today only); ② one that **ended and she has not seen** — cancelled by the driver, expired, she left for a driver delay, or completed and not yet rated — until you send `POST /bookings/{booking}/seen`, for up to 7 days; ③ the **soonest upcoming confirmed** one — a `PENDING` request is never on the card (TRIP-01); ④ a **completed ride still waiting for her stars**, inside the rating window, only when nothing is upcoming. A ride she cancelled herself is not shown. |
| `nextJourney.phase` | **The state the card switches on**, decided by the server: `scheduled` (F3P-02/03) · `driver_en_route` (F3P-04, the run has started) · `driver_arrived` (F3P-05, the driver's GPS-checked "I've arrived" for her) · `on_board` (F3P-06, she is checked in and not yet dropped off) · `driver_delayed` (F3P-07: 5 min after departure with the run not started, or the run started but the driver has not arrived 5 min after her pickup time, or the car passed her stop) · `cancelled_by_driver` (F3P-08) · `expired` (F3P-09, the driver never started and the day was closed) · `exited` (F3P-10, she pressed Leave Without Fee) · `completed` (F3P-11). `status` and `trip.status` are unchanged — switch on `phase`, not on them. |
| `nextJourney.tripSessionId` | The run's **session** id, once the driver has started it; `null` before. Not the trip id. Use it for `GET /safety/live-shares?tripSessionId=`, SOS and the `private-trip.{tripSessionId}` channel. |
| `nextJourney.daysMask` | The days she rides — her requested days, or the commute's days. Sat 1 … Fri 64. |
| `nextJourney.pickup` | `{label, at, local, lat, lng, isExact}` — "Your agreed pickup · Rehab Gate 2 · 07:05". `label`/`lat`/`lng`/`isExact` are `meetingPoint`'s (fuzzed, label `null`, until confirmed). **`at` is her pickup time** — departure plus the drive to her stop — and is the same instant her arrival grace counts from. `meetingPoint` stays. |
| `nextJourney.dropoff` | `{label, lat, lng, isExact, promisedArrivalAt, promisedArrivalLocal, estimatedArrivalAt, estimatedArrivalLocal}`. The promise is the day's; `null` when the driver promised no arrival (always on a Return). The estimate is when the run is expected at her drop-off. |
| `nextJourney.live` | `{pickupEtaAt, arrivalEtaAt, progressPercent, driverArrivedAt, graceStartsAt, graceEndsAt, boardedAt, stopsBeforeYou, comingFromLabel, remainingMeters}` (`graceStartsAt` / `graceEndsAt`: her 5-minute grace on arrived, as on `GET /trips/{trip}/location`; `null` in other phases. `stopsBeforeYou`: stops before her pickup on en-route, `0` on arrived, `null` on board), **only** while `phase` is `driver_en_route` / `driver_arrived` / `on_board`, or `driver_delayed` on a run that has started (filled as en route); `null` otherwise. `pickupEtaAt` + `progressPercent` (to her pickup) on en-route; `driverArrivedAt` and `progressPercent: 100` on arrived; `arrivalEtaAt` + `progressPercent` (to her drop-off) + `boardedAt` on board. `pickupEtaAt` is the same live time as `navigation-route` (routed from the car's latest position, 4.9); otherwise ETAs are counted from the last stop the car reached plus the itinerary's measured leg times, never in the past; `null` when no itinerary was built. `progressPercent` stops at 99 until the car is recorded there. **Poll `/home` every 30 s while `live` is not null**, and not otherwise. |
| `nextJourney.canLeaveWithoutFee` | Show **Leave Without Fee** only when `true`. It calls `POST /bookings/{booking}/exit-without-fee` (4.9) — the same server finding, so it is never refused when this is `true`. Also `true` mid-run when the driver has not arrived 5 min after her pickup time, or the car has passed her stop. |
| `nextJourney.checkIn` | `{answer, canAnswer, freeUntil, freeUntilLocal}` (P-22). `answer` is `coming` or `null`. Show **Yes, I'm coming** (`POST /bookings/{booking}/attendance {answer: "coming"}`) and **Skip tomorrow** (`POST /bookings/{booking}/skip`) while `canAnswer`. Skipping before `freeUntil` (12 h before departure) is free; after it, it is a late cancel. |
| `nextJourney.driverStartLocal` | The driver's planned leave time, plus any running-late minutes (P-21): "Nour starts about 7:05 AM". |
| `nextJourney.pickup.walkMinutes` | Walk to the pickup, from the walk estimate (P-21). It starts at her saved **Home** place on a going ride and her saved **Work** place on a way back (P-04), else at the origin of her request; the leave-now push uses the same walk. `0` when unknown. |
| `watching` | `{count, items[]}`: her watched routes (P-08), newest first, at most 5: `{demandId, originLabel, destinationLabel, state: watching, matchCount}`. `matchCount` counts the trips found for it that still take requests. `count` is every active watch. |
| `recentSearches[]` | Up to 5 rows of `GET /me/recent-searches` (P-03), with both counts. Show them when she has some; otherwise show `GET /places/popular`. |
| `canceledTrip` | Today's drive the driver cancelled after it started (owner decision 8), until the day ends or she books another: `{bookingId, tripId, commuteId, originLabel, destinationLabel, driverName, date, departureAt, departureLocal, cancelledAt, searchedFrom}`, or `null`. |
| `nextJourney.live.progressPercent` | 0–99, the bar under the card. Before boarding: the car's way to her pickup, time elapsed over time expected. **On board:** her own ride along the stored road, `1 − remainingMeters ÷ (her pickup → her drop-off)`; the clock only when no position has arrived yet. |
| `nextJourney.live.remainingMeters` | While she is on board: metres left to her drop-off, along the run's stored road from the car's last GPS point ("18 km left"). No routing call. `null` in the other phases, or before the car sends a position. |
| `nextJourney.live.comingFromLabel` | The last stop the driver passed, or his start label (P-24): "Nour is coming from Rehab Gate 10". `null` once she is on board. |
| `nextJourney.endedAt` | When it was cancelled / expired / she exited; `null` otherwise. With `cancellationFeePiastres` (`0` → "no fee to you" / "no penalty"). |
| `nextJourney.alternatives[]` | Up to 2, **only** on `cancelled_by_driver` / `expired` / `exited`, else `[]`: `{commuteId, tripId, departureAt, departureLocal, originLabel, destinationLabel, seatsAvailable, driver{publicFirstName}}`. The first two of `GET /bookings/{booking}/alternatives` (refreshed every 5 min); suggestions, nothing booked. "Find Alternative" opens that endpoint for the full list. |
| `nextJourney.alternativesCount` | How many rides `GET /bookings/{booking}/alternatives` lists, on the same states as `alternatives[]`; `null` otherwise. |
| `nextJourney.sameCancellation` | `null`, or `{count, firstDate, lastDate}` when the driver cancelled **several of her days in one action** (for example, deleted the commute). The card is the **first** of those days and stands for all of them: show one notice ("Omar cancelled 12 days, 13 Nov – 2 Dec"); one `seen` clears them all. Dates are `YYYY-MM-DD`. |
| `nextJourney.isSeen` | `false` until you call `POST /bookings/{booking}/seen`. **Call it once the ended or completed card has actually been on screen**, not when `/home` merely loads; the next `/home` then moves on. |
| `nextJourney.completedAt` · `canRate` | F3P-11: when she was set down, and whether **Rate** shows (`false` once she rated or the window closed). Rating is `POST /bookings/{booking}/rating` (4.13). |
| `nextJourney.attendance` | `{coming, away, awaiting, total}` over that day's riders: `coming` answered yes, `away` skipped the day, `awaiting` booked with no answer. The driver is not counted. |
| `nextJourney.vehicle` | `make`, `model`, `colour`, `seats`, and `plateNumber` **only when the booking is confirmed**. |
| `nextJourney.meetingPoint` | `null` means the standard point — which is the run's own origin, already in `originLabel`. A non-null value is a specifically agreed pickup. |

#### `POST /bookings/{booking}/seen` — signed-in, passenger only

She has seen how this journey ended (HOME-1). No body. Stamps `outcomeSeenAt` on the booking the first time; repeat calls are harmless and keep the first time. Returns the booking (4.7).

For a `CANCELLED_BY_DRIVER` card it also marks seen **every other day of the same cancellation** (the
days in `nextJourney.sameCancellation`), so `/home` moves on to her next commute.

- `409 BOOKING_NOT_ENDED` with `fields.status` unless the booking is `CANCELLED_BY_DRIVER`, `EXITED_DUE_TO_DRIVER_DELAY` or `COMPLETED`.
- `404` if it isn't her booking.

#### `GET /rides/overview` — the Rides tab in one call (P-33)

ETag/`304` as Home (1.14), at most 12 queries.

| Key | Meaning |
|---|---|
| `next` | The next ride's card (the `homeCard` shape of `GET /home`, `kind: booking`), or `null`. |
| `requests` | `{stack, top, count}`: her requests and seat offers waiting for an answer or not yet seen (not the waiting lists). `stack` is Home's P-20 stack, `null` under two. `top` is the one card (the `homeCard` shape) when there is exactly one, else `null`. |
| `waitingLists[]` | One row per trip whose waiting list she is on: `{commuteId, seatRequestId, driverFirstName, weekdays[] (sat…fri), card}`. `seatRequestId` is the first of her waiting requests on that trip. |
| `watching[]` | Her watched routes, as on Home. |
| `bookedThisWeek` | `{items[] {bookingId, date, time, driverFirstName, from, to, direction}, total}`: her remaining booked rides up to Friday (the week is Sat → Fri, Cairo), at most 3, with `total` for "All · 8" (`GET /my-bookings?scope=upcoming`). |
| `needsYouCount` | The red dot on the Rides tab; equal to `GET /home` → `needsYouCount`. |

#### `GET /driver/home` — signed-in

Screen 23. **A passenger who has never applied to drive gets an empty payload, not a 404** — the
role switch lives on this screen, and a 404 would make tapping "drive" look broken.

| Field | Meaning |
|---|---|
| `greetingName` | |
| `upNext` | **The one card Home shows (D-01)**, or `null`: `{label, seeAllCount, homeCard}`, the same wrapper as `GET /home`. `label` is the section heading: `now` · `today` · `needs_you` · `up_next` · `waiting` · `paused`. `homeCard.kind` is `drive` (a drive, or a trip that is a draft, paused or pausing), `seat_request` (then `homeCard.request` is the row of `pendingRequests.items`) or `account` (fee, papers, verification). Order: `drive_live` → `drive_today` → `paper_expired` · `fee_overdue` · `request_new` · `photo_retake` · `fee_due` (due within 48 h) · `paper_ending` · `setup_unfinished` · `verification_unfinished` · `trip_pausing` → `drive_next` → `verification_checking` · `open_no_request` · `trip_paused`. |
| `needsYouCount` | How many of his cards are `NEEDS_YOU`. Also `0` on the empty payload. |
| `drive` | **Home's drive slot (H2 → H17)**, shown under the search card whatever needs him, or `null`: `{label, reason, commuteId, tripId, destinationLabel, card, stopped}`. `card` is the drive's card (1.15), `null` on a stopped trip. `label` is `now` · `today` · `up_next` · `waiting` · `paused` · `stopped`; `reason` is the drive's card reason (`drive_live` · `drive_today` · `drive_next` · `trip_pausing` · `trip_paused` · `verification_checking` · `open_no_request`) or `trip_stopped`. `tripId` is the run's for `drive_*`, else `null`. `destinationLabel` names the trip ("To Smart Village"), on every drive. A stopped trip (`operation: STOPPED`) wins over `drive_next` and below: `stopped` is `{reason, sinceLocal, originLabel, destinationLabel}`, `reason` its `operationReason` (`licence_expired`, `debt_unpaid`, …) and `sinceLocal` the Cairo date it stopped; `null` on every other drive. |
| `needsYou` | **Home's Needs you list**: `{count, items[]}`, at most 2 items, then "See all · `count`". Each item is `{kind, reason, id, commuteId, destinationLabel, details}`: `kind` `account` (`paper_expired` · `fee_overdue` · `photo_retake` · `fee_due` · `paper_ending`, `details` as in `upNext.details`) or `seat_request` (`request_new`, `details.request` the row of `pendingRequests.items`, `commuteId` and `destinationLabel` its trip). Order: `paper_expired` → `fee_overdue` → `request_new` (oldest first) → `photo_retake` → `fee_due` → `paper_ending`. `count` is the account items plus `pendingRequests.count`. |
| `upNext.details` | What the card needs to draw itself, by reason, or `null`: `draft` (setup unfinished: the `draft` of `GET /driver/drives` plus `demandRiders`), `verification {done, of, next, actionItem, groups, trip}`, `checking {expectedHours, demandCount, trip}` (riders waiting for his trip while he is checked, D-10), `debt` (`owedPiastres, dueAt, ridersThisWeek, daysMask` or `overduePiastres, wasDueAt, lateFeePiastres, lateFeePercent, stopsAt`), `paper` (the paper ending soonest), `roadDemand` (`GET /commutes/{commute}/road-demand`, on `open_no_request`, and on `drive_next` / `drive_today` for the run's going trip). `trip` is `{commuteId, originLabel, destinationLabel, startDate}` for the trip waiting for his checks, or `null`. `ridersThisWeek` counts the riders booked on his drives this settlement week (Sat → Fri) and `daysMask` the weekdays he drives in it. `stopsAt` (ISO) is when driving stops if the overdue fee is still unpaid. |
| `tripsRidersNeedCount` | How many trips riders need across Cairo ("No fixed trip? Trips riders need · 14", D-02). |
| `commission` | `{percent, minPiastres}`: the YuGo fee today, for "you keep" lines before a trip exists. |
| `isVerified` | `true` once his driver checks are approved. |
| `ridersNearYou` | While he has no trip: up to 3 trips riders need near his saved Home, `{clusterKey, destinationLabel, riders, fromAreaLabel, arriveByLocal, typicalDaysMask}`. Riders are counted, never named. |
| `verification` | `{overall, completed, of, licenceExpiresAt, actionItem, suspensionReason, groups}` — the checklist of 4.4 without `items`; `groups[]` is `{key, state, detail}` for the four steps (`detail` as on `GET /driver/verification`) (`id_selfie` · `driving_licence` · `car_licence` · `car_photos`), in order. `null` for an account that is not a driver. |
| `expiredRun` | The run that expired today, or `null`: `{tripId, commuteId, originLabel, destinationLabel, departureAt, departureLocal, expiredAt, expiredLocal}`. Goes away by itself at the end of that local day. |
| `nextRun` | The soonest run that has not finished, on **any** day, or `null`. A run not started after its departure stays here, on its own local day, until the sweep expires it. |
| `nextRun.commuteId` / `tripId` / `groupId` | |
| `nextRun.phase` | **Switch on this.** `scheduled` (more than 30 min away) · `starting_soon` (within 30 min, D-0032) · `in_progress` (`PREPARING`, `EN_ROUTE`, `IN_PROGRESS`) · `not_started` (past departure) · `late` (at or past `startDeadlines.lateAt`). The 30 min is a server setting. |
| `nextRun.originLabel` / `destinationLabel` | |
| `nextRun.departureAt` / `departureLocal` / `departsInMinutes` | `departsInMinutes` is the server's countdown; see 1.5. |
| `nextRun.isToday` | Derived from the **local** clock of the journey, not the server's. |
| `nextRun.status` | The trip's status (`SCHEDULED`, `PREPARING`, `EN_ROUTE`, `IN_PROGRESS`…). The car at a pickup reads `EN_ROUTE`. |
| `nextRun.promisedArrivalAt` / `promisedArrivalLocal` | The day's promise, per-day overrides included. `null` when none was promised: drop "arrive by". |
| `nextRun.startedAt` / `startedLocal` | When the driver tapped start. `null` until then. |
| `nextRun.canStart` | The checks `POST /trips/{trip}/start` runs, so it is not refused when this is `true` (short of something changing between the two calls). |
| `nextRun.startOpensAt` / `startOpensLocal` | When the start window opens. `null` once started. |
| `nextRun.startDeadlines` | `{warningAt, warningLocal, lateAt, lateLocal, expiresAt, expiresLocal}` from the server's settings: do not hard-code 5, 10 and 20. For a run not started that is within 3 h or late, with a booked rider; `null` otherwise (a run nobody booked has no deadlines). **Leaving free starts at `warningAt`**, not `lateAt`. |
| `nextRun.leaveBy` | `{at, local, lateWarning}` — "Leave by 7:10" from the traffic-aware route to the day's promised arrival (TRIP-29). Only for a run not started yet, leaving within 3 h, with a promised arrival; `null` otherwise. `lateWarning: true` when traffic means leaving at the scheduled departure would be late. Refreshed every 5 min. |
| `nextRun.seatsTotal` / `seatsTaken` / `seatsOpen` | |
| `nextRun.waitlistCount` | People waiting who could take **this date**: a recurring member whose days include it, or a one-day request for this trip. Not somebody who paused or said she is away that day. `0`, never `null`. |
| `nextRun.attendance` | The same four counts as above. |
| `nextRun.collectPiastres` | **What to take at the door** — the sum of the frozen prices. |
| `nextRun.keepPiastres` | **What is hers** once the platform's fee is settled. Two figures because with cash they are different numbers and she needs both. Both sum what was frozen per booking, so a price change tomorrow moves neither. |
| `nextRun.passengers[]` | `bookingId`, `person` (5.1), `commitment`, `requestedDaysMask`, `seatsReserved`, `pickup`, `attendanceStatus`. |
| `nextRun.card` | The run's drive card (1.15), as on `GET /driver/drives` rows, for the Next drive row under a fee or paper card. |
| `nextRun.stops[]` · `nextRun.nextRider` | While the run is under way (XH10Driving): `stops[] {label, shortLabel, done}` from the drive plan, for the stop line (the same done state as `GET /trips/{trip}`: the start is done once the run starts, a pickup once its riders are checked in), and `nextRider {firstName, label, plannedLocal}`, the next rider still to collect ("Then Rana at Rehab Mall 2 · 7:20 AM"), or `null`. `[]` and `null` before the run starts. |
| `nextRun.live` | While the run is under way, the driver's live bar (TLiveBar, TLiveBarWait, TLiveBarDrop); `null` otherwise: `{phase: to_pickup · waiting · to_dropoff, nextStop {label, etaMinutes (`null` until the first GPS point), plannedLocal}, nextRiders[] (first names at the next pickup), waitingFor {firstName, graceEndsAt} (only while waiting), inCar[] (riders already in from the stop he waits at, "Mariam is in"), onBoard[] (everyone in the car), arriveEtaLocal}`. Read from the same drive view as `GET /trips/{trip}` and the lock screen. It may lag up to 15 s; any check-in, wait, drop-off or position refreshes it at once. |
| `nextRun.cantCome[]` | Every rider who said they can't come to this run, whenever they said it (H14 "Rana and Sara can't come today", or "tomorrow" when said the evening before): `{bookingId, firstName, pickupLabel}`. A rider who left the trip or switched to another is not listed. Empty otherwise. |
| `nextRun.passengers[].pickup` | `{lat, lng}` exactly — she has to drive there, and she approved it. **`null` means the standard meeting point**, i.e. the run's origin. |
| `nextRun.passengers[].attendanceStatus` | Her evening answer (`coming`), or `null` when she has not answered. A rider who skipped is no longer in the list. |
| `notices[]` | Up to 5, newest first, from the last 24 h, on runs that have not left: `{kind, rejoinedWaitlist, bookingId, tripId, commuteId, person, seatsReleased, seatsOpen, departureAt, departureLocal, at}`. `kind` is `seat_opened` (a passenger cancelled or left without a fee) or `passenger_switched` (she moved to another commute). **One event, one notice:** a switch also opened a seat, offered to the waiting list automatically, and has no second `seat_opened` notice. `rejoinedWaitlist` says she is on this commute's list for that day now; always `false` on `seat_opened`. |
| `pendingRequests.count` | **Every** waiting request, not the length of the list. A driver with eleven should see 11. |
| `pendingRequests.items[]` | The first 5, oldest first, each the same row as `GET /driver/seat-requests` (4.7: `rider`, `fit`, `days`, `suggestedStop`, `impact` and the rest), so the card needs no second call. The figures are ready in the response: the route effect is normally saved in the background, and a read that finds it out of date measures it before answering (that read is slower). `impact` is `null` only when it cannot be measured (4.7). `card.updated` (`seat_request`) is sent when a saved figure changes. |
| `waitlist.count` | Distinct people waiting across all this driver's commutes: one person waiting on two days counts once. |
| `pausedCommutes` | How many of this driver's commutes are paused, for any reason. `nextRun` can be `null` with this above 0. |
| `pause` | H15 (D-29): `{ commuteId, state: pausing|paused, from, toldRiders[] { firstName } }` for a pause he set, or `null`. While `pausing`, `toldRiders` are the riders booked from `from`, and the card is `trip_pausing` (ranked with the needs-you cards, above the next drive); once `paused`, they are the riders who lost seats, and the card is the `waiting` label `paused`. |
| `unreadNotifications` | The bell badge: the same number as `GET /notifications` → `meta.unreadCount`, as on `GET /home`. Also on the empty payload. |
| `pausedCommuteReasons` | Why trips are not driving, each once: `paused` (the driver paused it) or the `operationReason` of a stopped one (`debt_unpaid`, `driver_suspended`, `account_suspended`, `licence_expired`, `vehicle_suspended`, `gender_review`, `by_staff`). `pausedCommutes` counts `ACTIVE` trips whose `operation` is not `RUNNING`. Read this to choose the message: `overall` stays `verified` for a debt suspension. |
| `stats.onTimeRate` | `null` until it has been computed from completed runs. **Show a dash, not 0%** — a 0% badge on somebody's first morning is a number nobody earned. |
| `stats.completedTrips` | |
| `badges` | The 3-tab bar (D-01): `{drives, drivesMoneyDot, profileDot}`. `drives` is `pendingRequests.count`; `drivesMoneyDot` is `true` while the YuGo fee is due or overdue; `profileDot` is `true` while a paper ends within 30 days or has ended. The later days of the week are `GET /driver/drives/week`. |

#### `GET /driver/onboarding-summary` — "Each seat EGP 85 · you keep EGP 68" (D-03, D1.1)

Signed in, no driver application needed. At most 12 queries.

`data` is `{typicalSeatPiastres, keepPiastres}` for the caller's saved **Home → Work** (`GET /me/places`), or
**`null`** when either place is not saved or they are within 200 m of each other: hide the line.

| Key | Meaning |
|---|---|
| `typicalSeatPiastres` | One seat on that road at today's settings: the same road length and formula as `GET /commutes/{commute}/price`. |
| `keepPiastres` | What the driver keeps of it: seat − YuGo fee, the fee being `max(round(rate × seat), minimum)`. |

The price uses the active car once its seats are approved (its tier and seats). Before that it assumes a
**Standard** car divided by the minimum number of seats (3), so a Comfort or larger car can change the figure
after review. It is a preview: each published day freezes its own price.

#### `GET /driver/profile` — the driver's profile in one call (D-33, D-39)

ETag/`304` (1.14). `{drives, rating, ratingsCount, reliability, drivingSince (YYYY-MM), areaLabel, car {id, make,
model, colour, year, seats, plateNumber, state}, paperEndingSoon {key, endsAt, daysLeft} | null, fee
{owedPiastres, dueAt}, rulesSummary[], locale, account {fullName, nameLocked, genderLocked}, verifiedPapers[]}`.
Name and gender come from the ID and are locked (fix through Help); `verifiedPapers` lists the papers on file
and not ended (`car_licence`, `driving_licence`, `national_id`). An account in driver mode that hasn't applied yet
gets an empty profile (`drives: 0`, `car: null`, `verifiedPapers: []`, name and gender not locked), never a `404`.
Switching to riding uses the existing role switch.

#### `GET /driver/drives` — the Drives tab in one call (D-28; D5.1–D5.1d, D7.3)

ETag/`304` as Home (1.14). **At most 3 rows per section**, with `total` for "See all · N".

| Key | Meaning |
|---|---|
| `requests` | `{needsYou, rows[], waitingList}`, or **`null` when nobody is waiting for his answer** (hide the section). Rows are the pending requests, best fit first then nearest deadline: `{seatRequestId, firstName, kind (one_ride · every_week), leg (going · return), daysLabel ("Sun 6 Dec" for one ride, "Sun–Thu" or "Sun, Tue" for every week, in the request's language), fit (fits · costs), addedMinutes, pickupLabel}`. `addedMinutes` is `0` on `fits`, the saved minutes she adds on `costs`, or `null` before they are measured; `pickupLabel` is the pickup she asked for. `waitingList` counts riders on his waiting lists. |
| `today` | `{date, items[], total}`. Each drive `{tripId, commuteId, date, leg, leaveAtLocal, destinationLabel, riders, riderNames, finishedAtLocal, seatsTaken, seatsTotal, card}` (`card` is 1.15). `riderNames[]` are the booked riders' first names in booking order; `finishedAtLocal` (`Y-m-d H:i:s`) is when a done drive ended, else `null`. |
| `draft` | His unfinished setup, or `null`: `{commuteId, stepsDone, stepsTotal (3: route, days and time, car and seats), missing[] (route · days · time · seats), legs[] {leg, label, state (set · not_published)}}`. |
| `trips` | `{items[], total}`: each trip `{commuteId, label ("Rehab → Smart Village"), daysLabel, legs (going, return), seats, arriveByLocal, leaveAtLocal, status, pausedFrom}` (`arriveByLocal` the promised arrival of a going trip, `HH:MM`, or `null`; `leaveAtLocal` its leave time); a going trip and its linked way back are one item. `status`: `paused` once the pause has started, `pausing` while a pause is scheduled for a later date (new requests are closed, drives go on), else `open`. The full list is `GET /commutes`. |
| `week` | This week, Sat → Fri Cairo: `{from, to, days[] {date, drives[]}, total, noDrives[]}`. `days` are the next days with drives from today (at most 3); `total` counts the week's drives; `noDrives` lists the dates with none. |
| `fee` | `{soFarPiastres, projectedPiastres, dueAt, weekSoFarPiastres, weekFrom, weekTo, overdue}`: owed now, owed once this week's booked riders are dropped off, and when it is due. `weekSoFarPiastres` is what this fee week (`weekFrom` Sat → `weekTo` Fri, `Y-m-d`, Cairo) has added so far, older weeks left out. `overdue` is `{owedPiastres, lateFeePiastres, dueAt, stopsDrivingAt}` while money from a week whose Friday has passed is unpaid, else `null`: `owedPiastres` the overdue part, `lateFeePiastres` the late fees inside what he owes, `dueAt` (ISO) the Friday he missed, `stopsDrivingAt` (ISO, or `null`) when driving stops if it stays unpaid. |
| `ridersNeedTrip` | `{items[], total}`: trips riders need near his saved Home (D-43), the item shape of `GET /driver/trips-riders-need`. |

#### `GET /driver/drives/today` · `GET /driver/drives/week` — optional `?from=YYYY-MM-DD` (any day of the week; default this week)

The See all lists: every drive today (`{date, items[], total}`), and every day of that Sat → Fri week (`{from, to,
days[], total, noDrives[]}`), with the drive shape above.

## 4.12 Safety (screens 16, 26, 32, 44)

> SOS, trusted contacts, incident reports with evidence, blocking somebody, and sharing a live trip.
>
> **Screens** 16 · 26 · 32 · 44 · **Shapes** —

🔴 **Everything in this section is reachable by a signed-in account and nothing more.** No
verification gate, no complete-profile requirement, no active trip. That is deliberate and it is the
most important thing to know before you build these screens: somebody in trouble at a roadside will
not finish uploading a national ID first, and a 403 at that moment would be the worst answer this
platform could give. These routes sit in the same tier as "see that I am suspended" and "revoke a
stolen phone".

So **do not gate the Safety button in your own navigation either.** It should be reachable from a
half-finished sign-up.

#### `POST /sos` — the emergency button

**Request — every field optional.** An empty body is a valid SOS.

| Field | Meaning |
|---|---|
| `isDiscreet` | 🔒 A **silent** alert: no sound, no vibration. For the situation where being seen to ask for help is itself the danger. **The server cannot enforce this — your client must.** |
| `lat` / `lng` | Where they are, if the phone knows. Both or neither. |
| `tripSessionId` | The run they are on, if you happen to know it. **The server looks it up otherwise**, and an id it does not recognise is ignored rather than refused — a stale session must not turn an emergency into a 404. |

🔴 **The record is written the instant you call this, before any countdown finishes.** The countdown
guards against an accidental tap and runs on the phone; it does not gate the record. If the phone is
taken or its battery dies during those ten seconds, a design that waited for confirmation would have
no trace that anything happened. So: call this first, then show the countdown, then offer cancel.

Answers `201` with the SOS.

| Response field | Meaning |
|---|---|
| `id` | Pass to the cancel endpoint. |
| `countdownSeconds` | How long to count down. Copied onto the row when it was raised, so it is the window actually in force — do not hard-code 10. |
| `isDiscreet` | Echoed back. |
| `cancelledAt` | `null` unless it was taken back. |
| `respondedAt` | When a human first picked it up. `null` until then. **Show this** — it is what tells the person somebody is actually looking. Since 2026-10-05 the safety desk sets it from the dashboard, so it really does change while the alert is open. ⚠️ There is no endpoint to re-read an SOS yet: today the app learns it from the cancel refusal (`error.fields.respondedAt`, below). A push when somebody picks it up is Phase 12. |
| `resolution` | `false_alarm` · `resolved` · `escalated_police`, once decided. `null` while open. |

🔒 The responder's identity is deliberately **not** returned. An operator handling an emergency is a
member of staff doing their job, and naming them gives an angry or unwell caller a human target.

#### `POST /sos/{sos}/cancel` — "it was an accident"

🔒 **Nothing is deleted.** The row stays with a cancellation time on it, because a pattern of presses
cancelled seconds later — same route, same driver — is exactly the signal a safety team needs, and it
is invisible if each one erases itself. Your copy should not promise deletion.

Refuses with `SOS_ALREADY_RESOLVED` (409) if it was already cancelled, or **if an operator has
already picked it up** — `error.fields.respondedAt` says when. Show that differently: "I cancelled
it" and "somebody is calling me" are different situations to be in.

#### `GET` / `POST /safety/emergency-contacts` · `PATCH` / `DELETE .../{contact}`

Trusted contacts. **Request:** `name`, `phone`, `relationship`, `autoShareTrips`, `isGuardian`.

**The list** answers `meta: {limit, canAdd, autoShare, autoShareContactId, autoShareAvailable}` next to `data`: `limit` is
the cap (3 today, a setting), `canAdd` is whether another contact fits right now. Show
"{count} of {limit}" and hide **Add** when `canAdd` is `false`. Somebody who kept 4 or 5 from before
has `canAdd: false`. `autoShare` is her account switch (below); `autoShareAvailable` says whether the
server can deliver the link at all. Show the switch only when it is `true`.

| Response field | Meaning |
|---|---|
| `id`, `name`, `relationship` | As entered. |
| `phone` | The **full** number, because this is the owner reading their own list and a masked number cannot be checked for a typo. |
| `autoShareTrips` | `true` on the **one** contact who gets the auto-share link. `PATCH .../{contact} {autoShareTrips: true}` picks her and every other contact of hers becomes `false`. `meta.autoShareContactId` is the same id. |
| `isGuardian` | Elevated access during an emergency. |
| `verifiedAt` | Always `null`; contacts are not confirmed (owner decision 2026-11-16). Ignore it and show no "unconfirmed" label. |

Rules you will hit:

- **Capped at 3** (SAFE-14; it was 5 until 2026-10-31) — `EMERGENCY_CONTACT_LIMIT_REACHED`, 422,
  with the limit in `error.fields`. This list is who receives somebody's location; an unbounded one
  is a way to broadcast their movements. Somebody who already kept 4 or 5 keeps them all; she just
  cannot add another until she is below 3.
- **The number is normalised**, so the same contact cannot be added twice in two formats
  (`EMERGENCY_CONTACT_DUPLICATE`, 409).
- **A number that is not an Egyptian mobile** answers `422 VALIDATION_FAILED` with `error.fields.phone`,
  on add and on edit.
- **Her own number is refused**: `422 EMERGENCY_CONTACT_SELF`, with `error.fields.phone`, on add and on
  edit. A trusted contact who is herself would receive her own location and nobody else would.
- **Changing the number clears `verifiedAt`.** Carrying it across would mean a "verified" badge on a
  number nobody ever reached.
- **Adding a contact texts them once**: "<Name> added you as a trusted contact on YuGo", in her app language. Nothing else is asked of them. Staging records it: `GET /testing/safety/contact-messages`.
- **Removal is immediate and unconditional.** Do not add a confirmation dialog: somebody removing a
  contact may be doing it quickly and quietly, and every extra step is a step taken while they may be
  watched.

🔒 There is no endpoint that returns anybody else's contacts. Another person's list is a 404, and an
empty list for a stranger is genuinely empty.

#### `PUT /safety/auto-share`

`{ "enabled": true | false, "contactId"?: "01…" }` → `{ "enabled": true, "available": true, "contactId": "01…" | null }`. The **Share live trip
automatically** switch, one for the whole account (SAFE-14). Off by default. `contactId` picks the one
contact at the same time. With the switch on and no contact picked, nothing is sent; when she has exactly
one contact and turns the switch on, that contact is picked.

When it is on and `available` is `true`, each time a trip of hers leaves (the run goes from
`PREPARING` to `EN_ROUTE`, as passenger or as driver):

- The server makes one live share for **the chosen contact only**, `source: "AUTO"`, and sends that
  contact one SMS with the link, in her app language. It ends with the trip like a manual one.
- **Switched on, or a contact picked, while her run is already under way**: the link goes out at once
  for that run (owner decision 2026-11-16).
- They appear in `GET /safety/live-shares`, so she can stop each one there.
- Once per trip: nothing is sent again at a later pickup.
- A message that could not be delivered has its link ended at once.
- She gets `live_trip_auto_shared` (4.14), or `live_trip_auto_share_failed` when no message went out.
- Removing a contact ends that contact's links at once.

It never alerts anybody in an SOS: auto-share only sends the live-trip link.

`available` is `false` when staff turned the feature off or no SMS gateway is set up. Then the switch
is stored and nothing is sent.



#### `POST /incidents` — file a report

**Request:** `category` (required), `description`, `bookingId`.

| Category | |
|---|---|
| `harassment` · `identity_mismatch` | Treated as **critical** |
| `unsafe_driving` · `dropped_early` · `women_only_misuse` · `safety_concern` | **high** |
| `other` · `false_arrival` | **medium** |
| `no_show` · `payment` · `lost_item` · `abusive_review` | **low** |

The last four arrived with Feature 03 (X-7, 2026-10-31): `false_arrival` — the driver said she had
arrived and was not there · `dropped_early` — put out of the car before the drop-off ·
`women_only_misuse` · `abusive_review`. ⚠️ Today each is a report a person reads; what it then does
to a fee (freezing a no-show fee, F-9, F-12) arrives with the fee work. **Audio evidence is not
accepted** — Q-007 is still open.

A **suspended** account can still file, read and appeal reports: these routes don't need an active
account. `POST /account/suspension/appeal` is the appeal against the suspension itself.

**`safety_concern`** (HISTORY-9, 2026-11-01) is the report form's "Safety concern" — send it instead
of `other`, which ranks **medium**; this one is **high** (4-hour deadline), with unsafe driving. Map
the form's six reasons as: Safety concern → `safety_concern` · Unsafe driving → `unsafe_driving` ·
Harassment → `harassment` · False arrival → `false_arrival` (live) · No-show → `no_show` · Other →
`other`.

🔴 **There is no `severity` field and there must not be.** It is decided from the category by the
server. A reporter cannot be asked to rate their own emergency — somebody who has just been harassed
is not in a position to choose between "medium" and "high" — and a client that could set it would own
the ordering of the safety queue.

🔴 **There is no `reportedUserId` field either.** Who the report is about is derived from the booking.
Accepting it would be a way to put a mark against a stranger.

Both `description` and `bookingId` are **optional**. A report about somebody impersonating a Rafeeq
driver has no booking, and that is exactly the report the platform most needs to receive; somebody
shaken may not want to type at all.

Rate-limited per user per hour, generously — a `429` carries `Retry-After`. `INCIDENT_NOT_REPORTABLE`
(422) means the `bookingId` is not one of theirs.

🔴 **Within 24 hours of the journey** (SAFE-08). With a `bookingId`, the report is refused with
`REPORT_WINDOW_CLOSED` (409) once 24 hours have passed since that journey ended — when the run
finished, or, for a morning that never ran, its departure time. A journey that is still to come or
still under way can always be reported. Without a `bookingId` there is no window. The 24 is an admin
setting (`safety.report_window_hours`); don't hard-code it — hide "Report" on trips older than a day
and let the server have the last word.

#### `GET /incidents` — paginated · `GET /incidents/{incident}`

| Response field | Meaning |
|---|---|
| `category`, `description` | As filed. |
| `severity` | The platform's judgement. See above. |
| `id` · `createdAt` | ✅ On every report, in the `POST` answer and in the list (HISTORY-11): `id` is the 26-character report id, `createdAt` when it was filed. |
| `caseNumber` | The short reference she reads out to support, e.g. `RP-308712` (`RP-` and six digits). On the `POST` answer, the list and the single report. Show this, not `id`. |
| `status` | `OPEN` · `UNDER_REVIEW` · `ESCALATED` · `RESOLVED` · `CLOSED` · **`APPEALED`** (she appealed the decision and the team is looking again — show it as "under review"; HISTORY-10). |
| `slaDueAt` | When the platform has undertaken to respond by, written when the report was filed. Fixed rather than recomputed — a deadline that can be recalculated is one that can be quietly moved. |
| `resolution` / `resolvedAt` | Set when the safety team resolves or closes the report — `null` before that, including while it is `ESCALATED`. `resolution` is **free text written by a member of staff to the reporter** (up to 255 characters, in whatever language they wrote it), so render it as a message from Rafeeq, not as a status label, and with `dir="auto"`. The reason for an escalation is internal and never appears here. |
| `bookingId` | The journey, when one was named. |
| `evidenceCount` | How many files are attached — now correct on the list too (it was always `0` there before 2026-11-01). |
| `appeal.count` | Appeals made, 0–2. |
| `appeal.appealableUntil` | **Show Appeal until then**; `null` = not appealable now (not decided yet, being looked at again, both appeals used, or 48 hours passed). |
| `appeal.needsNewEvidence` | The next appeal is the second: ask her to attach a new file first (`POST /incidents/{incident}/evidence` is open while the report can still be appealed). |

**`?bookingId={booking}`** (HISTORY-8) — only her reports about that journey, for the past trip's "My reports". Same shape, same own-reports rule: a booking id that is not hers simply returns nothing. Not 26 characters → `422`.

**Order:** newest first (`createdAt` descending, then `id`), on both the full and the filtered list (HISTORY-11).

🔒 **Own reports only, and that includes the person a report is about.** Showing the subject what was
said about them, in the reporter's own words, is how a report becomes a reason for a confrontation.
The reviewer's identity and the reported person's id are not returned either.

#### `POST /incidents/{incident}/appeal` — appeal the decision (HISTORY-10)

**Request:** `reason` (required, 10–1000 characters).

The rule is D-0021's: **one appeal, then a second only with new evidence, then final**, each within
**48 hours of the decision** (`resolvedAt`). "New evidence" is checked by the server — more files
attached than when the first appeal was made — so for a second appeal, upload first, then appeal.
Answers `201` with the report, now **`APPEALED`**: back in the safety team's queue, unassigned, with a
fresh `slaDueAt`. When they decide again it returns to `RESOLVED`/`CLOSED` with a new `resolution`
and a new 48 hours.

| Refused | `422 VALIDATION_FAILED`, `error.fields.appeal[0]` |
|---|---|
| Not decided yet (`OPEN` · `UNDER_REVIEW` · `ESCALATED` · `APPEALED`) | `NOT_DECIDED` |
| Both appeals used | `NO_APPEALS_LEFT` |
| More than 48 hours since the decision | `APPEAL_WINDOW_CLOSED` |
| Second appeal with no new file | `NEW_EVIDENCE_REQUIRED` |

`404` for somebody else's report. Show the button from `appeal.appealableUntil`, not from your own
clock maths. The person a report is about never sees it, so they appeal what was done to them (a fee
or warning) on those endpoints instead.

#### `POST /incidents/{incident}/evidence` — attach a photograph

`multipart/form-data`. **Request:** `kind` and `file`.

| Field | |
|---|---|
| `kind` | `photo` for a picture taken at the scene, `screenshot` for a capture of messages or of the app. |
| `file` | JPEG, PNG or WebP, up to 6 MB. |

🔒 **Images only, and the other kinds are refused rather than quietly accepted.** `video`, `audio`
and `document` exist in the schema and are a `422` here. The reason is worth passing on: stripping a
file's metadata is done by re-encoding it, and there is no equivalent for a video or an audio
container. Accepting one would mean either storing it unsanitised — handing over the GPS and device
identifiers inside it — or claiming a protection that is not there. If your users need to send
video, tell us and we will build the pipeline rather than widen this rule.

🔒 **The GPS in the photograph is stripped server-side**, along with all other metadata, and the
image is re-encoded as JPEG. This matters more here than anywhere else in the product: a photograph
taken at the scene of an incident carries the coordinates of **where the person was standing when
they were frightened**, and they meant to photograph a car. Do not rely on stripping it on the
device — but do tell the person what they are sending.

🔴 **Nothing can be un-attached.** The table is chain of custody and is never deleted, at any access
level, by anybody. So **confirm before uploading** rather than offering a remove button you cannot
honour. This is the one place in the API where a client-side mistake is permanent.

Answers `201` with the attachment's metadata. Errors:

| | |
|---|---|
| `INCIDENT_EVIDENCE_LIMIT_REACHED` (422) | Five files per report. `error.fields.limit` carries the number — read it rather than hard-coding five. |
| `INCIDENT_CLOSED` (409) | The case is finished. The message tells the person to file a new report, which is the right move: a file on a closed case is a file nobody will read. |
| `DOCUMENT_REJECTED_BY_SCANNER` · `DOCUMENT_UNREADABLE` (422) | The bytes failed the scan, or are not a decodable image however they were named. |
| `DOCUMENT_DIMENSIONS_TOO_LARGE` (422) | 🔴 **The picture is too many pixels, which is not the same as the file being too big.** 16 megapixels; `error.fields.maxMegapixels` carries the limit. A modern phone shooting at full resolution will hit this, so **downscale before uploading** — nothing here needs more than 2400px on the longest side and we resize to that anyway. The same limit applies to every image endpoint in the API (identity documents and vehicle documents included). |
| `404` | Not the caller's report. |

#### `GET /incidents/{incident}/evidence` — what is attached

| Response field | Meaning |
|---|---|
| `id`, `kind` | As attached. |
| `purgeAfter` | The date the file may be destroyed, fixed when it was uploaded. **Show it.** Somebody who sends a photograph of a bad moment is owed the answer to "how long do you keep this", and a date on the screen is a better answer than a policy page. |
| `createdAt` | When it arrived. |

🔒 **No path, no URL and no hash — not now and not later.** A stored path never appears in a payload;
the reporter knows what they sent, and the reviewer reads it through the dashboard, which
authenticates against a different user table entirely. So there is nothing here to forward and
nothing to adjust into a guess at somebody else's file. The flip side, and you should design around
it: **your client cannot show the user a thumbnail of what they attached.** Keep your own local copy
if the screen needs one.

#### `GET` / `POST /safety/blocked-users` · `DELETE .../{user}`

**POST request:** `userId`, `reason` (optional, **never shown to the blocked person**).

| Response field | Meaning |
|---|---|
| `id` | The block. |
| `userId` | Who was blocked. |
| `person` | Their public summary (5.1), so the list is recognisable without naming anybody fully. |
| `reason` | What the blocker wrote, to themselves. |

🔴 **The block works in both directions immediately.** Neither of you will appear in the other's
search results from the next search on. Blocking one-directionally would mean somebody who blocks a
person they are afraid of still showing up in *that person's* results — the protection would run the
wrong way.

🔒 **Nothing tells the blocked person.** No notification, no marker in any payload they can read, and
the list is one-directional: **who I blocked, never who blocked me.** Somebody blocking a person they
are frightened of must not thereby inform them of it. Your UI must not leak it either.

🔴 **Blocking cancels every upcoming booking the two of you share** (Feature 03 X-4, 2026-10-31) — every
`CONFIRMED` seat on a day that has not set off, whichever of you is the driver. Each is cancelled **as
the blocker**, through the ordinary cancellation, so the normal rules apply: her reliability record
takes the usual mark and the ordinary fee is charged — **real money since 2026-11-01** (as the driver,
the cancel fee by notice per seat; as a passenger, a late cancel inside 12 hours). A run already under
way is not touched. 🔒 The blocked person gets the ordinary `booking_cancelled` notification and
**nothing else** — no reason is written on the booking (`cancelledReason` is `null`), because both
sides can read it. Completed history is untouched.

`CANNOT_BLOCK_SELF` (403) · `ALREADY_BLOCKED` (409).

#### `GET /safety/blocked-users/preview?userId=` — before the confirm button

What blocking this person would do, from the same query the block runs — so what you show is what
happens.

| Response field | Meaning |
|---|---|
| `bookingsToCancel` | `[{ bookingId, tripId, departureAt, role }]`, soonest first. `role` is **her** side of that booking (`passenger` · `driver`). Empty when there is nothing to cancel — then skip straight to the plain confirm. |
| `feePiastres` | What the normal cancellation rules will charge her for them — **the real amount**, computed by the same rules the block then applies (X-4, D5). As the driver: per confirmed seat by notice (16h+: 0 · 10–16h: 10 % · < 10h: 25 %). As a passenger: the late-cancel fee on her own counter for each seat inside 12 hours of departure — dropped later if the seat is refilled, so this is the most it can cost. `0` when nothing is that close. **Show it on the confirm sheet whenever it is not `0`.** |
| `reason` | Which rule the fee comes from, to word it: `driver_cancel` · `late_cancel`, or `null` when `feePiastres` is `0`. |

Same refusals as the block, so the preview is no better a way to test whether an id exists:
`CANNOT_BLOCK_SELF` (403) · `404` for an id that is nobody.

#### `POST /trips/{trip}/live-share` — Share Live Trip

A temporary link somebody sends a trusted contact: "this is the car I am in, here is where it is."

🔴 **The response carries `url` and `token` exactly once.** Nothing can reproduce them afterwards —
only a hash is stored, and re-reading the share gives its view count rather than its link. So **pass
`url` to the share sheet in the same breath**: if your client drops it, the only recovery is to
create a new share. Do not cache it, do not log it, do not put it in analytics.

**Request:** `contactId` only, and it is optional. A share with no contact named is a link the person
sends themselves, which is how it will mostly be used — pasted into whichever chat they wanted. A
`contactId` must be one of **their own** emergency contacts; anything else is a `404`.

There is **no `expiresAt` field and there must not be.** How long a link lives is policy: a share
that outlived its journey would be a standing window onto wherever that person goes next, and
letting the client choose would put that one API call away.

Answers `201`.

| Response field | Meaning |
|---|---|
| `url` | 🔴 **The whole thing. Shown once.** Hand it to the share sheet. Shape: `https://<host>/s/<token>`. |
| `token` | The same credential on its own, for a client that wants to build its own copy string. Treat it exactly like `url`. |
| `id` | The share, for revoking it later. **This is safe to keep**; the token is not. |
| `tripSessionId` | The run it describes: the run's **session** id, not the trip id. |
| `sharedWithContactId` | The contact, when one was named (also on an automatic share). |
| `sharedWithName` | That contact's name, or `null`. |
| `expiresAt` | When the link stops working. **Show it** — the person should know how long they have exposed. |
| `isActive` | Whether it works right now. |
| `endedAt` | When it stopped working (ended by the ride, revoked, or expired), else `null`. |
| `viewCount` / `lastViewedAt` | Whether anybody opened it. See below. |

🔒 **A link ends with the ride it describes.** A passenger's links end at **her drop-off**, and at any
other end of her ride (end early, exit without fee, no-show, her cancellation, the run cancelled).
The driver's links end when the **run** completes or is cancelled. After that `isActive` is `false`,
`endedAt` is set, and the public page shows the "no longer available" page.

Refuses with `TRIP_NOT_STARTED` (409) **until the car is actually out** — `error.fields.tripStatus`
says where it is instead. A link made before the run starts would be a page saying nothing, and one
made after it finishes is a window onto a journey that is over. A `404` means the caller is not on
this run: only the driver, or a passenger holding a live seat, may share it.

#### `GET /safety/live-shares` — paginated · `DELETE /safety/live-shares/{share}`

The caller's own links, newest first. `?tripSessionId=` keeps one run's links; `?tripId=` does the same by the trip id. Each has
`source`: `MANUAL` (Share live trip) or `AUTO` (auto-share). 🔒 **Without tokens, and that is not an oversight** — being able to re-read
them would mean a stolen access token could harvest every link a person ever made. The list gives
`isActive`, `expiresAt`, `viewCount` and `lastViewedAt`.

🔴 **`viewCount` is not analytics, so put it on the screen.** For somebody who shared a link because
they felt uneasy, "did they actually look?" is the question they opened the screen to answer.

`DELETE` ends it now rather than at its expiry, and takes effect on the next view. `200` with
`isActive: false`; `LIVE_SHARE_ALREADY_ENDED` (409) if it was already revoked, `404` for somebody
else's.

#### `GET /s/{token}` — the page the contact opens. **Not yours to call.**

Not under `/v1`, no auth token, returns HTML, absent from the OpenAPI document. The only route in
the platform that serves real data with no authentication, and it is written as if the URL were
public — because in practice it is: it gets forwarded and screenshotted.

What the page shows is deliberately narrow, and it is worth telling the user, because it is the
reassurance that makes them willing to share at all:

- **shown** — the driver's public first name, the car (colour, make, model, plate), where it is now,
  where it is going, when it is due
- **not shown** — anybody's phone number, full name or address · the other passengers, who did not
  consent to being named to this viewer at all · the GPS history · any id

🔒 The reason is that the viewer is a stranger to the **driver**. She never agreed to share anything
with this person, and the passenger cannot consent on her behalf. So the page carries what somebody
needs to act in an emergency and nothing that is still useful to them tomorrow.

Expired, revoked and never-existed all render the **same** page with the same `404`. Do not write
copy that distinguishes them: a page that said "this link has expired" would confirm that a guessed
token was once real.

---

## 4.13 Ratings (screen 37)

> Rating each other after a journey, the public reviews that result, and reporting an abusive one.
>
> **Screens** 37 · **Shapes** —

🔴 **Double-blind.** Neither person can see what the other wrote until **both have rated, or seven
days pass.** This is not a UI rule you are being asked to honour — the API does not return the other
person's rating at all until then, and there is no endpoint that would. Build the screen knowing the
data is simply not there yet.

Three consequences you will meet, each of which exists to close a way round the design:

1. **The rating window closes when the reveal happens.** One window, not two. If you could still
   rate on day eight, you could wait for day seven, read what they said, and answer it.
   `RATING_WINDOW_CLOSED` (409).
2. **An edit is refused the moment the rating becomes visible**, whatever `editableUntil` said. The
   edit window is for fixing a typo in the minute after writing; without this rule, "rate five
   stars, wait for the reveal, read theirs, revise mine to one" would be two ordinary API calls.
   `RATING_NOT_EDITABLE` (409).
3. **Nothing tells you whether the other person has rated.** Not a field, not a count, not an
   average that moved. **Do not write copy that implies it** — "waiting for them" is precisely the
   fact being withheld.

#### `GET /ratings/pending` — what screen 37 is launched from

Not paginated: this is the handful of journeys somebody still owes a rating on.

| Response field | Meaning |
|---|---|
| `bookingId` | Pass to the submit endpoint. |
| `tripDate` | Which journey, so the screen can name the day. |
| `person` | Who it is about — the public summary (5.1), the same shape as everywhere else. |
| `direction` | `passenger_to_driver` or `driver_to_passenger`. Decides which tags your screen offers: `GET /ratings/tags?subject=driver` for `passenger_to_driver`, `subject=passenger` for `driver_to_passenger`. |
| `rateableUntil` | When the chance goes. **Show it**; a rating that silently becomes impossible is worse than a countdown. |

A journey drops off this list when it is rated **or** when its window closes. It never carries the
other person's rating or whether one exists.

#### `POST /bookings/{booking}/rating`

| Field | |
|---|---|
| `stars` | **Required**, 1–5, whole stars. There are no halves in the design. |
| `comment` | Optional, ≤1000 characters — **but not on cancelled-seat feedback** (`kind: canceled_booking`, X-2, BOOK-41): that is **stars only**, and a `comment` or `tags` there answers `422` on the field. Hide the box on that screen. **Keep it optional in your UI too** — somebody who had an uncomfortable ride may well give three stars and not want to write about it, and requiring a reason is how a rating screen becomes a form people abandon. |
| `tags` | Optional. About a **driver**: `on_time` · `safe_driving` · `clean_car` · `friendly` · `quiet`. About a **passenger**: `on_time` · `ready_at_pickup` · `friendly` · `quiet`. Read them, with their labels, from `GET /ratings/tags`. A tag for the other side answers `422 VALIDATION_FAILED` on `tags`. Repeats collapsed. 🛑 `great_company`, `comfortable` and `would_ride_again` are gone (2026-11-29). |

🔒 **There is no `userId` and no `direction` in the request, and there will not be.** Who the rating
is about is read from the booking. A field naming the subject is a way to put stars — or a comment —
against a stranger, which is why `reportedUserId` is absent from the incident request for the same
reason.

Answers `201` with **your own** rating, which is the one thing you may read before the reveal.

| Response field | Meaning |
|---|---|
| `stars`, `comment`, `tags` | What you wrote. |
| `kind` | 🔴 **New.** `completed_ride` or `canceled_booking` — see below. It changes three behaviours, so branch on it. |
| `isVisible` | Whether anybody else can see it yet. 🔴 **`false` says nothing about whether they have rated** — it is also false when nobody has. Always `true` immediately for `canceled_booking`. |
| `editableUntil` | Until when you may change it, or `null` once you cannot. Null covers both reasons — the clock ran out, or it became visible — because your behaviour is the same either way and distinguishing them would hint at theirs. **Exactly the rule `PATCH` enforces** (2026-11-01): never a time already past, and **kept on `canceled_booking` feedback**, which stays editable while visible. |
| `editedAt` | Set if it was changed. |

**What is rateable** (pinned by `HistoryRatingRulesTest`, HISTORY-7): `COMPLETED`, and
`ENDED_EARLY` (she was in the car for part of it — rated as `completed_ride`); plus, for the
**passenger only**, stars-only feedback on `CANCELLED_BY_DRIVER`. Everything else — `NO_SHOW`,
`EXPIRED`, `CANCELLED_BY_PASSENGER`, `EXITED_DUE_TO_DRIVER_DELAY`, `PENDING`, `CONFIRMED`, and the
driver on a seat he cancelled — is refused with `422 TRIP_NOT_RATEABLE`.

Errors: `TRIP_NOT_RATEABLE` (422 — the journey has not happened, or the cancellation was not the
driver's; `error.fields.bookingStatus` says which) · `RATING_WINDOW_CLOSED` (409) ·
`RATING_ALREADY_SUBMITTED` (409) · `404` for a journey the caller was not on.

##### Canceled Booking Feedback

🔴 **A passenger whose confirmed seat the DRIVER cancelled can now rate her, even though no ride
happened** (Feature 03 v5). The same endpoint; the server decides the `kind`.

| | |
|---|---|
| **Who** | Only the passenger, and only on a booking with status `CANCELLED_BY_DRIVER` — which includes seats lost to a **paused commute** or a **replaced vehicle**. A passenger who cancelled her own seat still cannot rate anybody, and the driver cannot rate a passenger for a journey she called off: both answer `422 TRIP_NOT_RATEABLE`. |
| **Visible at once** | `isVisible: true` on creation. There is no second rating to wait for — the driver cannot rate back — so double-blind has nothing to protect and would only delay it. **Do not show it as "pending reveal".** |
| **Editable while visible** | Unlike a completed-ride review, which locks the moment it becomes readable. With no counterpart to read, "rate low, read hers, revise" is not a thing that can happen here. |
| **Not in her star average** | These stars are shown under their own heading and deliberately do not move `rating` anywhere. v5 displays them "distinct from completed-ride review" and gives cancellations their own instrument, the Reliability Score — counting them twice would punish one event twice. |
| **The window** | Runs from the **cancellation**, not the departure. A pause can cancel a morning three weeks out, and measuring from the departure would open the window before anything happened. |
| **The driver can report it** | `POST /ratings/{rating}/report`, exactly as for any review. |

On a public profile this comes back as its own block, **separate from `reviews`**:

```
"reviews":                  { "count": 12, "items": [...] },   // journeys that happened
"canceledBookingFeedback":  { "count": 1,  "items": [...] }    // seats that were cancelled
```

> 🔒 Keep them separate on screen too. Somebody deciding whether to rely on this driver is asking
> two different questions — what she is like to ride with, and whether she turns up — and one merged
> list of stars answers the first with evidence about the second.

#### `PATCH /ratings/{rating}` · `GET /ratings/mine` — paginated

The same fields as submitting; **every field optional**, and a field **left out is unchanged**
(HISTORY-5, 2026-11-01):

| Body | Result |
|---|---|
| `"comment": null` (or `""`) | The comment is **cleared**. |
| `comment` left out | Unchanged. |
| `"comment": "text"` | Replaced, ≤ 1000 characters. |
| `"tags": []` (or `null`) | Tags cleared. Left out: unchanged. |
| `stars` left out | Unchanged. |

On `canceled_booking` feedback a comment or tags are still refused (`422 VALIDATION_FAILED` on the
field); clearing them is fine. `404` for somebody else's rating — **not a 403**, because confirming
that one exists would itself say they had rated. **There is no delete** — a rating cannot be removed,
only edited while `editableUntil` is set (B-3, owner decision 2026-11-01).

`GET /ratings/mine` returns what the caller wrote, visible or not. No filter applies to your own: a
person may always read what they said.

#### `GET /commutes/{commute}/reviews` — paginated · what people said about this driver

What screen 12's reviews section runs on (P2.6).

🔒 **Keyed on the commute, not on a person**, and that is deliberate rather than awkward: no payload
in this API returns a user identifier, so a `/users/{id}/reviews` route would have forced us to
start handing them out. You already hold the commute id from search.

**Review item** (the same shape on `GET /ratings/about-me` and on a public profile's `reviews.items`):

| Response field | Meaning |
|---|---|
| `id` | For reporting it, if it is about you. |
| `stars`, `comment`, `tags` | What was written. `comment` may be `null`. `tags` are keys (`on_time`, …); labels come from `meta.summary.tags` or `GET /ratings/tags`. |
| `reviewerFirstName` | The reviewer's public first name (`publicFirstName`), or `null` if she has none. **Never a full name.** |
| `createdAt` | ISO 8601, when it was written. |
| `relativeDate` | What to show: `this_week` · `last_week` · `YYYY-MM`. Weeks start on Saturday, Cairo time. |
| `canReport` | `true` only for the person the review is about, on a completed-ride review she has not reported yet. Show **Report** only when it is `true`. |
| `direction` | `passenger_to_driver` or `driver_to_passenger`. |
| `kind` | `completed_ride` · `canceled_booking`. |
| `wasEdited` | Whether the text was changed before it became readable. |

**`meta.summary`** (A-09) — the header above the list, read from the stored stats, never counted
on the fly:

```
"summary": {
  "average": 4.8,            // one decimal, null with no ratings
  "count": 52,
  "tags": [ { "key": "on_time", "label": "On time", "count": 41 }, ... ]   // every tag for this subject, in order, zeros included
}
```

Here the subject is always the commute's driver. 🔴 **Double-blind still holds:** a review is
listed only once both sides rated or the window closed, and a rating that is still hidden moves
neither `average`, `count` nor any tag count — they are recomputed at the reveal.

> Owner decision (P2.6 option B, Q-1, 2026-11-28): reviewers' first names and a relative date show
> everywhere. This replaces the anonymous, month-dated reviews; `month` is gone. The Terms and the
> Privacy text say so (BC-8).

#### `GET /ratings/about-me` — paginated · what was said about you

The same review item as above. Each item also has `reportedByMe` and `report`: the caller's
report on that review, `{ id, status }` or `null`. `status` is `PENDING` · `DISMISSED` (kept), and `UNDER_REVIEW`,
which nothing sets today (treat it as `PENDING`). A review whose report was upheld is hidden, so it
is no longer listed.

| Query | |
|---|---|
| `?subject=driver\|passenger` | `driver`: what passengers said about you as a driver (D6.5). `passenger`: what drivers said about you as a passenger (P9.4). Filters the list **and** picks `meta.summary`. Left out, the list has both and `meta.summary` is for `driver` when you have a driver profile, `passenger` otherwise — **send it**. |
| `?kind=completed_ride\|canceled_booking` | Pages each section on its own. |

`meta.summary` is the same shape as on a commute's reviews. `meta.byKind` gives
`{ completed_ride: { count, average }, canceled_booking: { count, average } }` whatever the filter —
use `canceled_booking.average` for the Reliability row. `average` is `null` with no ratings.

Canceled-booking feedback is **stars only** (SAFE-23): `comment` is always `null` and `canReport`
is always `false`.

Hidden reviews are not here either — double-blind is symmetric, and a subject who could read one
early would be writing her own rating with knowledge of it.

#### `GET /ratings/tags?subject=driver|passenger` — the tags to offer on the rating screen

Not paginated. `subject` is required (`422` without it). Labels follow `Accept-Language`.

```
GET /ratings/tags?subject=driver
→ 200  { "data": [ { "key": "on_time", "label": "On time" }, { "key": "safe_driving", "label": "Safe driving" },
                   { "key": "clean_car", "label": "Clean car" }, { "key": "friendly", "label": "Friendly" },
                   { "key": "quiet", "label": "Quiet" } ] }
```

`subject=passenger` gives `on_time` · `ready_at_pickup` · `friendly` · `quiet`.

#### `POST /ratings/{rating}/report` — "this review is abusive"

**Request:** `reason` is optional (3–255 characters when sent), so one tap is enough. Canceled-booking
feedback cannot be reported: `422` with `error.fields.rating: NOT_REPORTABLE`. A second report of
the same review answers `409 REVIEW_ALREADY_REPORTED`; read `reportedByMe` to show "Reported".

🔴 **A report flags for a human and takes nothing down.** The review stays on the profile and stays
in the average until a moderator decides otherwise, and the response says so (`reviewRemains:
true`). **Do not write copy promising removal.** If a report hid the review, "report every review
under four stars" would be a mechanical way to launder a record — and the people most motivated to
do that are exactly the ones a rating system exists to surface.

🔒 Only the **subject** of a review may report it. The reviewer gets a `404` (they wrote it), a
stranger gets a `404`, and so does a review that has not been revealed yet — all three
indistinguishable from a wrong id. `REVIEW_ALREADY_REPORTED` (409) for a second attempt.

#### `tier` on search — the Comfort filter

`GET /search/commutes` takes `tier=comfort` to show only Comfort cars (S-1). Each result's car carries
`tier` and `hasAc`; show the **Comfort badge** when `tier` is `comfort`. Every result's price is
`seatPricePiastres` — the only money figure a passenger is sent.

#### `minRating` on search — a hard filter

`GET /search/commutes` now takes `minRating` (1–5). It **excludes**, it does not rank — a passenger
who says she will not ride with anyone under four stars is stating a condition.

🔴 **A driver nobody has rated yet is still shown.** `null` means "not rated", never zero, and
hiding new drivers would both starve the platform of them and tell the passenger something untrue.
**Label the control accordingly** — "4+ stars (includes new drivers)" or similar — because
otherwise somebody who ticks it and sees an unrated driver will read it as a bug.

#### What ratings switch on elsewhere

Once a rating is revealed it feeds `rating` in the **public summary (5.1)**, which search results,
match details, group members and the driver's request review all already carry. Those have been
returning `null` since Phase 6 for want of ratings; they will start carrying numbers with no change
on your side.

🔒 Separate averages per direction — a person's rating as a driver and as a passenger are different
numbers on the same account. `null` still means "not rated yet" and **must not be drawn as nought
stars**.

---

## 4.14 Notifications (screen 22)

> The notification list and what the person has chosen to be told about.
>
> **Screens** 22 · **Shapes** —

What the platform tells a member on its own initiative. Every message lands in the **inbox**
(`in_app`) and, if the member allows it, is also **pushed** to each signed-in phone.

> ⚠️ **Push: FCM is built (D-0023), and switched on per server.** With `RAFEEQ_PUSH_DRIVER=fcm` and
> the Firebase service account installed, every push goes through FCM HTTP v1 — `notification`
> (title/body) plus `data`: the ids below **and `type` + `category`** (the same values the inbox
> returns), all strings — route a tap on `data.type`, e.g. `{"type":"seat_requested","category":"booking","seatRequestId":"…","notificationId":"…"}`.
> **iOS buttons (M4):** on the pushes the app draws buttons on, the APNs payload carries `aps.category` set to the push type: `pickup_suggested`, `seat_offered`, `evening_check`, `leave_now`, `driver_running_late`, `leave_now_driver`, and `seat_requested` only when the request fits (`data.fits` `1` with a `seatRequestId`). Every other push has no category.
> The other keys are **exactly the inbox row's `data`**, same names and values, for every type: the
> push and the row are written from one array, so one mapper serves both. **`notificationId`** is the
> inbox row's `id`, so a tap can mark it read; it is missing only when her in-app setting for that
> category is off (then there is no row).
> **The staging server is switched on (2026-11-11).** Until a server is switched over it records
> each push as `no_push_provider` and nothing reaches the phone. **Send the device's FCM token** at
> sign-in (`device.pushToken`) and refresh it through `PATCH /account/devices/current/security`
> (`pushToken`); a token FCM reports as `UNREGISTERED` is forgotten, so send a fresh one whenever
> Firebase gives you one. iPhone needs the APNs key uploaded into the Firebase project — no client
> change. **The inbox works either way** — `GET /notifications`, `meta.unreadCount` for the badge.

These four routes sit in the **signed-in** tier, not `active`: a member whose account was just put on
hold must still be able to read the notice that says so.

#### `GET /notifications` — paginated, newest first

| Response field | Meaning |
|---|---|
| `type` | What happened — **route on this**. Every value is in the table below. **Expect new values**; show an unknown one as a plain message. |
| `category` | `booking` · `payment` · `trip` · `safety` · `marketing`. |
| `group` | The preference group of the type (A-08), or `inbox_only` / `safety`. |
| `target` | **A-07:** `{kind, id, card, person, seatRequestId}` (`seatRequestId`: on a `seat_offer` target, the request behind it, for Leave the list; `null` on other kinds) — the request, booking, seat offer, change proposal, drive or watched route the row is about, with its card **as it is now** (1.15): "Nour suggests a new pickup" reads Needs you until answered, then Booked. `card` is `null` when the target was deleted; `target` is `null` for rows about no such thing (news, safety). `person` is `{firstName}` of the other person on it (her driver, or his rider), `null` on a drive or a watched route. Loaded in a fixed number of queries per kind for the page (a ride under way adds a few for its live state). |
| `title` / `body` | **Already in the member's language** — rendered when the message was sent, and stored as written. Show them as they are. Every type's `body` is a full sentence on its own and names who or what it is about (the driver or passenger, the day), so the inbox row can show `body` alone. Never empty: `announcement` and `staff_message` bodies are required on the dashboard. They never contain a phone number, an address or a full name: a push body appears on a lock screen. |
| `data` | Ids for the screen to open: `seatRequestId`, `commuteId`, `tripId`, `sosId`, `incidentId`. Never names. |
| `isRead` / `readAt` / `createdAt` | |

`meta.unreadCount` is the badge, counted over the whole inbox, not the page.

##### Every `type`, by who receives it

`data` holds ids only, all strings. Where a row says *no ids*, the amounts are already in `title` /
`body`: open the screen named. ⭐ marks types added or confirmed on 2026-11-01 (follow-up A6).

| `type` | To | Open | `data` |
|---|---|---|---|
| `seat_requested` | driver | the request card | `seatRequestId`, `kind` (`seat_request`) |
| `seat_request_sent` | passenger, **inbox only** (P-35) | her request | `seatRequestId`, `commuteId` (+ `requestGroupId`) |
| `seat_moved` | passenger moved to another weekday by a car change (D-36) | her booking; **Keep my day** calls `POST /bookings/{booking}/seat-move/decline` | `bookingId`, `commuteId`, `fromWeekday`, `toWeekday` |
| `trip_live_for_you` · `way_back_live_for_you` | passenger whose watch matched a trip just published from Trips riders need (D-45) | the trip page | `commuteId`, `demandId` |
| `trip_riders_need_near_you` | driver, **inbox only** (D-46) | Trips riders need | `clusterKey` |
| `support_reply` | both | the support chat (A-10, 4.20) | `conversationId` |
| `paper_renewed` | driver | his car (`GET /driver/vehicles/{vehicle}`) | `vehicleId`, `key`, `endsAt` |
| ⭐ `waitlist_application_received` | driver | the request card, as a waiting-list application (4.7) | `seatRequestId`, `kind` (`waitlist_application`) |
| `seat_approved` · `seat_declined` | passenger | her request / booking | `seatRequestId` (+ `commuteId` on approval; `requestGroupId` on a both-ways request; on a decline `reasonCode`, `alternativesCount`, `alternativesAroundLocal`). One per group. |
| `seat_request_expired` | passenger | her request | `seatRequestId`, `answerBy`, `alternativesCount`, `alternativesAroundLocal` (+ `requestGroupId`). Nobody answered by `answerBy` (P-14). |
| `pickup_suggested` | passenger | the request | `seatRequestId`, `commuteId`, `allowKeep` (`1`/`0`) (+ `requestGroupId`). Replaces `seat_counteroffered` (BC-10); one per group. |
| `pickup_change_requested` | driver | the pickup request (4.8) | `pickupRequestId`, `commuteId` (+ `commuteGroupId` or `seatRequestId`) |
| `pickup_change_approved` · `pickup_change_alternative` · `pickup_change_rejected` | passenger | the pickup request (4.8) | `pickupRequestId`, `commuteId` (+ `bookingId`, `commuteGroupId` for a member, or `seatRequestId`) |
| `pickup_change_alternative_accepted` | driver | the pickup request (4.8) | `pickupRequestId`, `commuteId` (+ `commuteGroupId`) |
| `seat_offered` | passenger on a waiting list | the offer (`GET /seat-offers/{offer}` with the `offerId`) | `offerId`, `tripId`, `commuteId` |
| `seats_offered_by_driver` | passenger on a waiting list | her offers | `commuteId`, `seatRequestId` |
| `booking_cancelled` | the other side | the booking | `bookingId`; when the driver removed her from one day also `commuteId`, `scope: day` ("Omar removed you from 8/11.") |
| `trip_day_cancelled` | passenger | the booking | `tripId`, `bookingId` |
| `trip_day_cancelled_by_platform` | passenger | the booking (offer Find another commute) | `tripId`, `bookingId` |
| `pickup_change_expired` | passenger | the pickup request | `pickupRequestId`, `commuteId`, `seatRequestId`? |
| `pickup_change_expired_for_driver` | driver | the pickup request | `pickupRequestId`, `commuteId`, `seatRequestId`? |
| `commute_paused_seat_cancelled` | passenger, when a trip is **stopped** (not the driver's pause); she is back on the waiting list | the commute | `commuteId`, `bookingId` |
| `commute_pausing` | passenger booked from the first day off (D-29) | her booking; it shows `pausedFrom`, `lastRideBeforePause`, `alternatives` | `commuteId`, `pausedFrom` |
| `commute_pause_cancelled` | the riders told, when the driver resumes before the first day off | her booking (nothing changed) | `commuteId` |
| `commute_resumed_seat_back` | a rider who lost her seat to a pause, on resume | her seat offers (`source: driver_resume`) | `commuteId`, `fromDate` |
| `vehicle_changing` | each booked rider when the driver activates another car (BC-7) | her booking | `bookingId`, `commuteId`, `fromDate` |
| `commute_deleted_seat_cancelled` | passenger (**not** on any list), once per rider after the undo window | her bookings; `alternatives { count, fromDate }` on the booking | `commuteId`, `bookingId`, `fromDate` |
| `time_change_received` | passenger asked about a change (P-31) | the proposal (`GET /change-proposals/{proposal}`); buttons **Keep riding** · **Leave for free** call `POST /change-proposals/{proposal}/respond` with `keep` / `leave` | `changeProposalId`, `commuteId`, `answerBy`, `effectiveFrom` |
| `time_change_reminder` | passenger who hasn't answered, 24 h before her `answerBy` | the proposal | `changeProposalId`, `answerBy` |
| `time_change_left` | passenger who didn't answer by `answerBy` | the proposal | `changeProposalId`, `commuteId`, `lastRideDate` |
| `time_change_applied` | keepers and the driver, on `effectiveFrom` | the proposal (passenger) / the trip (driver) | `changeProposalId`, `commuteId` |
| `time_change_answered` | driver (group `riders_answers`) | his proposal (`GET /driver/change-proposals`) | `changeProposalId`, `commuteId`, `response` (`keep` · `leave`) |
| `waitlist_terms_changed` | passenger on the waiting list, on `effectiveFrom` | the request; she stays on the list | `commuteId`, `seatRequestId`, `changeProposalId`, `effectiveFrom` |
| `departure_time_changed` | driver | that day | `scheduledTripId`, `commuteId` |
| `match_found` | passenger | the match | `commuteId`, `demandId` |
| `trip_starts_in_hour` · `trip_starts_soon` | `trip_starts_in_hour`: driver and each confirmed passenger; `trip_starts_soon`: passengers only | the trip | `tripId` + `bookingId` (passenger) or `commuteId` (driver) |
| `trip_started` · `driver_heading_to_you` · `driver_arrived` | passenger | the live trip | `tripId` (+ `bookingId`). `trip_started` goes to everybody when the run starts. `driver_heading_to_you` goes once to the **next** passenger in route order when the driver finishes the pickup before hers (checks that passenger in, or marks her a no-show); the first passenger of the run never gets it. `driver_arrived` follows "I've arrived" at her pickup. |
| `evening_check` | passenger, 21:00 the evening before | Yes, I'm coming · Skip tomorrow | `bookingId`, `tripId`, `pickupLocal`, `freeUntilLocal`, `skipIsFree` (`1`/`0`). Wording says whether skipping is still free (P-22). |
| `leave_now` | passenger, at pickup − walk − 2 min | Open the live map | `bookingId`, `tripId`, `walkMinutes`, `pickupEtaAt`, `pickupLocal` (P-23). Once per booking. |
| `drive_tomorrow` | driver, 22:00 the evening before | the plan | `tripId`, `commuteId`, `coming`, `away`, `noAnswer`, `leaveAtLocal`, `collectPiastres` (D-20). |
| `leave_now_driver` | driver, leave time − 15 min | Start drive · Running late | `tripId`, `commuteId`, `leaveAtLocal` (D-20). **Replaces `trip_starts_soon` for the driver.** |
| `driver_running_late` | passenger | the booking | `bookingId`, `tripId`, `minutes`, `newPickupLocal`, `newArrivalLocal` (P-27). |
| `rider_cant_come_today` | driver | the plan | `bookingId`, `tripId` (D-24). Instead of `booking_cancelled` when she cancels on the ride day. |
| `unpaid_reported` | passenger | the unpaid ride | `unpaidRideId`, `bookingId`, `settleBookingId`, `amountPiastres` (P-41). |
| `unpaid_dispute_decided` | passenger | the unpaid ride | `unpaidRideId`, `decision` (`upheld` · `overturned`) (P-41). |
| `rider_auto_booked` | driver | the request | `seatRequestId`, `kind`, `fits` (+ `requestGroupId`). A rider who fits was booked at once (D-17). |
| `seat_counteroffer_answered` | driver | the request | `seatRequestId`, `commuteId`, `choice` (`accepted` · `kept` · `declined`), `stopLabel` (+ `requestGroupId`). Replaces `seat_counteroffer_accepted` and `seat_counteroffer_declined` (D-16). |
| `commute_not_started_reminder` | driver, departure **+1 min** | Start | `tripId`, `commuteId` |
| ⭐ `commute_not_started_warning` | each passenger, **+5 min** — "driver late" | her booking (`driverDelay`) | `bookingId`, `tripId` |
| ⭐ `commute_still_not_started` | each passenger, **+10 min** | her booking | `bookingId` |
| `commute_day_expired` | each passenger, +20 min | her booking | `bookingId`, `tripId` |
| `passenger_ended_early` · `passenger_exited_driver_delay` | driver | the trip | `bookingId`, `tripId`. `passenger_ended_early` also carries `pricePiastres`, `nextSafeStopLabel`, `nextSafeStopEtaMinutes`, `nextSafeStopLat`, `nextSafeStopLng` and `navigateUrl` (D-26), never her reason. |
| `active_trip_cancelled` · `active_trip_cancelled_aboard` | passenger | alternatives (4.9) | `bookingId`, `tripId` |
| `early_drop_check` | passenger | "Did you ask to get off here?" (4.9) | `bookingId` |
| `late_boarding_warning` · `missed_commitment_warning` | passenger | warnings (4.2) | `warningId`, `bookingId` |
| `no_show_fee` · `late_boarding_fee` · `late_cancel_fee` · `late_cancel_fee_charged` · `late_cancel_fee_waived` | passenger | warnings (4.2), with the 48-hour appeal | `warningId`, `bookingId` |
| `no_show_dispute_decided` | passenger | Past trip for `bookingId`; the decision is in `noShow.dispute` | `bookingId`, `tripId`, `resolution` (`upheld` · `overturned` · `refunded`) |
| `driver_cancel_fee` · `driver_ended_trip_fee` · `driver_no_show_fee` · `driver_late_fee` | driver, one per act | the debt screen (4.16) in **driver** mode, with the 48-hour appeal | `side: driver`, `debtEntryId` (the fee line to appeal; `debtEntryIds` comma-separated when one act charged several seats) |
| `appeal_approved` · `appeal_declined` | the one who appealed | the debt screen / reliability | as relevant (`reliabilityEventId`) |
| ⭐ `debt_due_tomorrow` | driver, **Thursday** from the reminder hour, when this week's commission is unpaid — "commission due tomorrow" | the debt screen (4.16) | `side: driver` |
| ⭐ `debt_overdue` | driver, once a day after the Friday while anything is late — "commission overdue" | the debt screen | `side: driver` |
| `debt_late_fee_added` | driver, the day the +10 % is added | the debt screen | `side: driver` |
| ⭐ `debt_suspension_warning` | driver, the Thursday before suspension | the debt screen | `side: driver` |
| ⭐ `debt_payment_confirmed` · ⭐ `debt_payment_rejected` | whoever sent "I paid" — "payment confirmed (D5.7e) / not confirmed (D5.7f)"; `_rejected` also for `part_paid` | the debt screen in the `side`'s mode; on a confirmation with `commuteIds`, the paused commute | `side` (`driver` · `passenger`), `paymentId`; on `debt_payment_confirmed` for a driver also `commuteIds` (comma-separated, the commutes still paused for `commission_unpaid`; absent when none); on `debt_payment_rejected` also `reasonCode`, `receivedPiastres` (only when something arrived) and `stillOwedPiastres` |
| ⭐ `coupon_issued` | the harmed side, when staff give a coupon | the debt screen (coupons) in the `side`'s mode | `side` |
| `driving_suspended_for_debt` · `riding_suspended_for_debt` | the suspended person (**safety** — cannot be switched off) | the debt screen | `side` (`driver` on driving, `passenger` on riding) |
| `chat_message` | the other side | the thread | `bookingId` for a booking thread, or `seatRequestId` + `commuteId` for a request thread (4.15) |
| `announcement` | everyone, passengers or drivers — written by staff, **inbox only, never a push** | the screen in `data.link` if present (`home`, `driver_home`, `trips`, `payments`, `profile`, `help`), else the inbox | `announcementId`, `link` (optional) |
| `staff_message` | one member, written by staff (**safety** — cannot be switched off), **inbox only** | the inbox | *no ids* |
| `campaign_service` | members a staff campaign reaches (once, on set weekdays, or on a trigger such as "signed up and never booked") — about using YuGo, the **`reminders`** group (on unless she turns it off), push unless the campaign is inbox-only | the screen in `data.link` if present (same values as `announcement`), else the inbox | `campaignId`, `link` (optional) |
| `campaign_marketing` | the same, for offers and promotions — the **`news`** group, **off until she turns it on**, and not even in the inbox while it is off | as `campaign_service` | `campaignId`, `link` (optional) |
| `support_reply` | the member, when staff answer in her support chat (the **`messages`** group, on unless she turns it off), **push and inbox** | the support chat (4.20) | `conversationId` |
| `app_update` | members whose phone on that store has an older app version (or an unknown one) — once per version, when staff tick "notify users" (**trip** switch), **push and inbox** | the store: `data.storeUrl` (or call `GET /app/version`, 4.19) | `platform`, `version`, `storeUrl`, `minimumVersion`, `forceUpdate` |
| `live_trip_auto_shared` · `live_trip_auto_share_failed` | her, when auto-share ran as her trip left (**safety**) | Shared links | `tripId`, `tripSessionId`, `sentTo` (contact ids, comma-separated; not on `_failed`), `failedTo` (contact ids, comma-separated, may be empty) |
| ⭐ `rating_received` | driver, once per rating, when a passenger's rating about him is revealed (both rated, or the window closed) — group `messages` | `GET /ratings/about-me?subject=driver` | `ratingId` |
| `rating_due` · `rating_due_riders` · `rating_reminder` | passenger / driver | rate (4.13) | `bookingId` or `tripId` (+ `riderCount` on `rating_due_riders`). `rating_due` goes to each passenger at her drop-off (or at completion if still aboard), never on a `NO_SHOW`. `rating_due_riders` goes to the driver once when the run completes, if anybody rode. |
| `sos_picked_up` · `report_resolved` · `report_closed` | the reporter | the SOS / report | `sosId` / `incidentId` |
| `account_on_hold` · `account_reinstated` | the member (safety) | — | *no ids* |
| `driver_item_approved` · `driver_item_rejected` | driver (safety), per verification item | that item on `GET /driver/verification` — replace only it | `itemKey` (`government_id` · `selfie` · `driving_licence`, and on a rejection also `vehicle_registration` · `vehicle_details`), + `rejectionReason` on a rejection |
| `driver_verified` | driver (safety), once — the whole verification became `verified` (replaces `driver_documents_approved`) | driver mode | `driverProfileId` |
| `driver_documents_rejected` | driver (safety) — the application as a whole was sent back | the application | `driverProfileId` |
| `driver_item_expiring` | driver (safety), once per expiry date (replaces `licence_expiring`) | the licence item | `itemKey`, `expiresAt` |
| `driver_licence_expired` | driver (safety), once when the licence lapses | the licence item | `itemKey`, `expiresAt` |
| `driver_suspended` | driver (safety), when staff suspend driving | driver home | `driverProfileId` |

🔴 The debt reminders fire **once a day at most**, from `debt.reminder_hour` (an admin setting, 18:00
Cairo shipped), and never for somebody who owes nothing.

#### `PATCH /notifications/read`

`{ "ids": ["…", "…"] }` or `{ "all": true }`. Returns `{ "unreadCount": n }`. Ids that are not the
caller's are ignored rather than refused (refusing would confirm they exist).

**Mark unread** (item 48, 2026-11-24): add `"read": false`, e.g. `{ "ids": ["…"], "read": false }`. Same answer.

#### `DELETE /notifications`

Item 48 (2026-11-24). `{ "ids": ["…"] }` (up to 100) or `{ "all": true }`. Removes them from the inbox and returns
`{ "unreadCount": n }`. Ids that are not the caller's are ignored. A removed notification never comes back in
`GET /notifications` and stops counting in `unreadCount` and on Home.

#### `GET /notifications/preferences` · `PATCH /notifications/preferences`

Preference **groups** (A-08, D-41, BC-13): `{sections[] {role: passenger|driver, title, groups[] {key, section,
label, description, locked, enabled}}}`. `section` is `{key, title}`, the heading the switch sits under (PNotif,
XNotif): passenger `rides` (ride day, evening before, reminders) · `requests_routes` (driver answers, watched
routes, messages) · `money_account` (fees and warnings, news); driver `drives` (drive day, evening before,
reminders) · `riders` (new requests, riders' answers, messages) · `money_account` (YuGo fee, papers, news). `title`, `label` and `description` come localized (this screen only).
A switch governs the **push**; the inbox row is always written.

- Passenger: `ride_day` (locked) · `evening_before` · `driver_answers` · `watched_routes` · `messages` ·
  `fees_warnings` (locked) · `reminders` · `news` (starts off).
- Driver: `drive_day` (locked) · `evening_before` · `new_requests` · `riders_answers` · `messages` ·
  `yugo_fee` (locked) · `papers` (locked) · `reminders` · `news` (starts off). A key shared by both lists is one switch.
- `campaign_service` is in `reminders`, `campaign_marketing` in `news`. A `campaign_marketing` is written to the
  inbox only while `news` is on: the one exception to "the inbox row is always written".
- Safety types are always pushed. `seat_request_sent` and `trip_riders_need_near_you` are inbox only.
- `PATCH` takes `{ "groups": [ { "key", "enabled" } ] }` and returns the full screen. Turning a locked
  group off refuses the **whole** request with `422 NOTIFICATION_GROUP_LOCKED`.

🔴 **A silent SOS never pushes.** When an operator picks up a discreet alert, the member is told in
the inbox only — a phone that buzzes in a car with the person it was raised about is the one thing the
silent alert promised would not happen. Do not add a local notification for it either.

## 4.15 Trip chat (the "Message" button on screen 41)

> The scoped chat between a driver and a passenger who share a confirmed booking.
>
> **Screens** 41, the Message button · **Shapes** —

One conversation per **booking**, between that day's passenger and driver. Chapter 11 scopes it:
pickup clarification, arrival updates, minor delays — "not intended for long-term messaging". The
prototype's only entry point is the **Message** button beside **Call** on the driver's wait screen;
the passenger side opens the same conversation from the trip.

**When it is open.** From **24 hours before departure** until **2 hours after the run is completed**
(or, if nobody ever completes the run, 12 hours after departure plus those 2 hours). A cancelled
booking has no conversation. All three numbers are platform settings — read `meta.opensAt`,
`meta.closesAt` and `meta.canSend` rather than computing them.

#### `GET /bookings/{booking}/messages` — paginated, newest first

| Field | Meaning |
|---|---|
| `mine` | The caller wrote it. There are only two people; no user ids are returned. |
| `body` | As written. |
| `containsContactInfo` | Always `false` for new messages: a message containing a phone number or an email is now **refused** (`CHAT_CONTACT_INFO_NOT_ALLOWED`, below). Can still be `true` on messages sent before 2026-10-06. |
| `readAt` | When the other person opened the conversation after it arrived. |
| `sentAt` | |
| `meta.canSend` | Whether a message can be sent right now. |
| `meta.opensAt` / `meta.closesAt` | The window. |
| `meta.otherParty` | The other person: `userId`, `publicFirstName`, `role` (`driver` or `passenger`, their role in this thread), `rating`, `ratingCount`, `completedTrips`, `trustLevel`, `verifiedLevels`, `sameOrganisation`, `onTimeRate`. The same card as everywhere else (`PersonSummary`). Never a phone number. |
| `meta.commute` | `originLabel`, `destinationLabel`, `departureAt`. Enough to draw the route card when chat opens from a push. |
| `meta.seatRequestId` | Booking thread only. The request this booking came from, or `null`. Its thread (`GET /seat-requests/{seatRequest}/messages`) stays readable, so the app can show the earlier talk above the booking thread. |
| `meta.events` | The thread's system lines, oldest first: `[{ "event": "picked_up", "at": "…" }]`. Not paginated, and always the whole list. Merge them with the messages by time. The app writes the wording, in the user's language. |
| `meta.live` | Booking thread only, for the chat header ("On the way · 6 min", "Next pickup · Rehab Mall 2 · 7:20 AM"): `{phase, etaMinutes, pickupLabel, pickupLocal}` while the ride is today and under way, `null` otherwise. `phase` is the Home card phase (`nextJourney.phase`); `etaMinutes` the driver's minutes to her pickup (`null` when not known, and once he has arrived); `pickupLabel` her pickup; `pickupLocal` her pickup time (`Y-m-d H:i:s`, Cairo). The same for both of them: on the driver's side it is this rider's pickup. |

**`meta.events` values.** The app shows each one as a centred line between the messages:

| `event` | When | Thread | The design's line |
|---|---|---|---|
| `request_sent` | The request was made | Request | Passenger: "Seat request sent · chat opened". Driver: "Seat request received · chat opened". |
| `waitlist_joined` | She joined the waiting list | Request | "You joined the waiting list · chat opened" |
| `counteroffered` | The driver sent a counteroffer | Request | "A chat message isn't acceptance. Review the counteroffer to agree." |
| `booking_confirmed` | The booking was made | Booking | "Booking confirmed" |
| `driver_arrived` | She was told the driver is at her pickup | Booking | "Your driver has arrived at your pickup point. Please meet your driver." |
| `ride_started` | The driver started the run (pushed on the socket at the start) | Booking, both sides | "Nour started the ride · 7:05 AM" |
| `picked_up` | The driver checked her in | Booking | "Picked up · 07:06" |
| `riders_in` | The riders at her stop were checked in. Adds `firstNames[]`: everyone checked in at that pickup (within 40 m), in the order they got in; `at` is the last check-in | Booking, **driver's side only** (pushed to him at each check-in there) | "Mariam and Sara are in" |
| `ride_completed` | She was dropped off, the run was completed, or she ended the ride early | Booking | "Ride completed · 08:09" |

A value the app doesn't know: skip it. More may be added.

**Opening the conversation marks the other person's messages read** — there is no separate call.

New messages and read receipts also arrive live: see **6.3**.

#### `GET /chat/quick-replies?context=passenger_live|driver_live|driver_hello&bookingId=` — on a booking you are part of

One-tap replies (A-06): `[{ key, text }]`, `text` in **your** language with the stop, pickup time, rider name and
wait minutes filled in (times read like the app's others: "6:27 AM" / "6:27 ص"). `passenger_live`: `at_gate` · `on_my_way` · `two_min_late` · `thank_you`; `driver_live`:
`two_min_away` · `at_stop` · `running_five_late` · `be_at_gate`; `driver_hello`: `welcome` · `see_you_at` · `i_wait`.
Keys come back prefixed (`passenger_live.at_gate`).

#### `POST /bookings/{booking}/messages` — `{ "body": "..." }`, 1–500 characters

Or `{ "quickReplyKey": "passenger_live.at_gate" }` instead of `body`: the server renders the text **in the
recipient's language** and stores the key (the message carries `quickReplyKey`). A key that is not hers to send
(a driver key from the passenger) gives `422` with `error.fields.quickReplyKey: UNKNOWN_QUICK_REPLY`.

`201` with the message. `CHAT_NOT_OPEN` (409, `error.fields.opensAt` / `closesAt`) outside the window.
**`CHAT_CONTACT_INFO_NOT_ALLOWED` (422, `error.fields.body`)** when the message contains a phone number
(Arabic or Western digits, spaced, `+20…`) or an email — nothing is stored or sent. Keep the user's text
in the input so they can edit it, and show `error.message`.
🔒 **The same `CHAT_NOT_OPEN` is returned when either person has blocked the other** — deliberately
indistinguishable, because "you cannot message her because she blocked you" tells somebody they were
blocked. Rate-limited per sender (`429` with `Retry-After`).

The other person gets a `chat_message` notification (4.14) that says **who** wrote, never **what** —
the body would otherwise appear on a lock screen.

#### `GET` / `POST /seat-requests/{seatRequest}/messages` — the same chat, before there is a seat

A second thread, on the **seat request**, so the two of them can talk while the driver is still
deciding. v5 scopes chat to the request, the booking or the waiting list — and this was the missing
one: a driver weighing a request could not ask *"could you be at the second gate instead?"*, and a
passenger could not ask anything at all about the car she is about to get into.

Same shapes, same refusals, same rate limit as the booking thread above. Two differences:

| | |
|---|---|
| **When it is open** | While the request is a **live question** — `PENDING`, `COUNTEROFFERED` or `WAITLISTED`. There is no window and no `opensAt` / `closesAt`: read **`meta.requestStatus`** and `meta.canSend`. |
| **When it closes** | The moment the request is answered. `409 CHAT_NOT_OPEN` with the status in `error.fields.status`. **The history stays readable** — show it. |

🔴 **It stays open through a counteroffer**, which is the moment it matters most: she has a decision
to make about a point she did not choose, and the only person who can explain it is the one who
proposed it. It also stays open while she is on the **waiting list** — the driver has already
approved her as somebody she would carry.

🔒 **A refusal closes it.** A driver who said no has said everything she owes, and a channel that
outlived her refusal would be a way to keep talking to somebody who declined to carry you.

⚠️ **An approved request closes its thread and the booking's thread takes over** — a different
conversation with the 24-hour window above. Do not expect the request history to appear there; keep
the entry point on the request card, as v5's "no Messages tab" implies.

⚠️ 🔴 **Chat is not consent.** v5 §2 says it in terms, and it is a rule about your UI as much as
ours: two people agreeing a corner in messages changes **nothing**. The meeting point moves only
through a counteroffer (4.7), which is structured and recorded — and a dispute is settled against
that, never against a thread. Do not add an "agree" affordance to a message.

#### `GET /bookings/{booking}/call` — the number behind the **Call** button

Returns `{ "phone", "name" }` — a dialable E.164 number and the first name to put on the dialler
screen. Nothing else.

🔒 **This is the only way to a phone number in the whole API, and that is deliberate.** It is an
endpoint rather than a field because a booking payload is fetched in lists, cached by your client
and logged by proxies — a number in it would be disclosed to all of that instead of to the person
who tapped Call. Every successful call writes a line to our security log saying who got whose.

**The two gates are not symmetric**, exactly as v5 specifies:

| Caller | Available from | Until |
|---|---|---|
| **Passenger → driver** | **Booking acceptance.** She is about to get into that person's car, and most of what she needs a phone for happens before it arrives. | Her seat stops being live. A completed ride still counts — "I left my bag in your car" only comes up afterwards. |
| **Driver → passenger** | **Only the one passenger she is next to pick up, and only after she has started the run.** | She collects her. Then the next passenger becomes reachable and this one stops. |

🔴 **A driver holding five confirmed bookings does not get five phone numbers.** "Next to pick up"
is read off her own itinerary — the earliest pickup she has not reached — so a number becomes
available at the moment she is actually approaching somebody and stops the moment she has collected
her. Build the driver's Call icon to appear and disappear with that, as the design draws it.

Refused with **`409 CALL_NOT_AVAILABLE`** and `error.fields.reason`:

| `reason` | Means |
|---|---|
| `booking_not_live` | The seat is cancelled or expired. |
| `trip_not_started` | The driver has not set off. (Driver side only.) |
| `not_next_pickup` | She is not the passenger being approached. The next pickup is known from `EN_ROUTE` onwards even if the driver hasn't opened navigation or sent a location (the server builds the day's itinerary). |

Somebody who is neither of the two gets **`404`**.

⚠️ **The number is not masked.** v5 says the call opens the device dialler, so what you get is the
real number. Masking behind a relay needs a telephony provider, which v5 defers — until then the
disclosure is narrowed by the gates above and logged. Do not cache it, do not store it, and do not
show it as text where it can be screenshotted: hand it to the dialler.

#### `POST /bookings/{booking}/typing` and `POST /seat-requests/{seatRequest}/typing` — no body

Tells the other person you are typing. `202` with `"data": null`. The other person gets `chat.typing`
on the socket (6.3).

- Call it when the user types, at most every 3 seconds. The server sends one signal per person per
  thread every 3 seconds (`chat.typing_interval_seconds`, a platform setting) and accepts extra calls
  with `202` without sending anything.
- There is no "stopped typing" call. The other side hides the bubble on its own.
- The same refusals as sending: `409 CHAT_NOT_OPEN` (same `fields`) when the thread is closed or the
  two are blocked, and `404` for anybody else.

#### `POST /messages/{message}/report` — `{ "reason": "..." }`

Only the **recipient** can report a message (404 otherwise). It files an ordinary report with the
safety team, quoting the message, and returns `{ "incidentId" }` — the report then shows in
`GET /incidents` like any other, with its status and the team's answer.

🔒 **This works on a request thread as well as a booking's**, and it is the thread where it matters
most: it is the one place two people talk with no relationship approved between them. On a request
report the incident simply carries no booking.

## 4.16 Money (screen 34, the group's `payments` tab, the Payments screen)

> What a member owes RAFEEQ and paying it, and a group's weekly statement. Online payment is not
> built — see 7.
>
> **Screens** 34 · **Shapes** —

🔴 **The passenger pays the seat price; RAFEEQ's commission is taken out of it** (D-03):
`commission = max(round(rate × seat), minimum)` (20%, at least EGP 8) and the driver keeps `seat − commission`
(PAY-48), frozen on each booking. On a **cash** trip the driver collects the whole seat at the
roadside, so the commission becomes a **debt she owes RAFEEQ** — written the moment the passenger is
dropped off.

🔴 **One person has up to two debts, never mixed** (PAY-08 → PAY-17):

| Side | What | Due | If unpaid |
|---|---|---|---|
| `driver` | weekly commission (and late fees) | **Friday 23:59 Cairo**; the week runs Saturday → Friday | after Friday: **+10 % once** for that week, no publishing and no new riders (`DRIVER_COMMISSION_OVERDUE`), booked rides continue · still unpaid after the **second** Friday: **driving suspended**, every upcoming trip cancelled with no fee, Passenger mode still works |
| `passenger` | fees (no-show, late cancellation…) | rides on her **next trip** as a separate line the driver collects | unpaid **14 days**, or over **200 EGP**: **booking suspended**, every upcoming seat cancelled (`RIDING_SUSPENDED_FOR_DEBT` on any new request or seat offer) |

There is **no amount cap** on driver debt any more (PAY-15): the old `debtCapPiastres` and
`isBlockedFromPublishing` are gone, and so is the old `/driver/balance`.

Paying is **"I paid"**: she pays with one of `paymentMethods` (InstaPay, Vodafone Cash, … in the order staff set
on the dashboard), then sends the **screenshot** of the success page. **Nothing comes off until staff see the
money** and confirm it; she is notified either way. YuGo absorbs any transfer fee: she sends exactly what she owes. Paying more than she
owes leaves a credit on the same side (never paid out). A suspension for debt lifts by itself once
it is paid (driver: nothing overdue; passenger: nothing owed).

#### `GET /account/debt`

| Field | Meaning |
|---|---|
| `driver` | Her driver side, or `null` for somebody who has never been a driver. |
| `passenger` | Her passenger side. Always there. |
| `payments[]` | Her last ten "I paid"s, newest first: `id`, `side`, `paymentMethodId`, `amountPiastres`, `reference` (optional, what she typed), `owedPiastres` (owed when she sent it), `status` (`pending_confirmation` · `confirmed` · `part_paid` · `rejected`), `hasReceipt`, `reasonCode` (on `part_paid` / `rejected`: `amount_short` · `unreadable` · `not_found` · `duplicate` · `wrong_recipient` · `other`), `receivedPiastres` (what arrived and came off; `null` when nothing did), `stillOwedPiastres` (owed right after the decision), `decisionNote`, `createdAt`, `decidedAt`. D5.7f reads "The screenshot shows EGP 50, and EGP 51 is owed" from `receivedPiastres` and `stillOwedPiastres`. 🔒 The receipt itself is never returned. |
| `coupons[]` | Her last ten coupons (PAY-34): `id`, `side`, `valuePiastres`, `bookingId`, `createdAt`. Already taken off her debt. |
| `reference` | Her own payment reference (`NOUR-2443` style), stable for ever; the InstaPay note. |
| `paymentMethods[]` | How to pay, **in display order**, set by staff on the dashboard (Money → Payment methods) without an app release: `id` (send it back as `paymentMethodId`), `type` (`instapay` · `vodafone_cash` · anything else: show the details to copy and go to the screenshot step), `label`, `subtitle`, `payTo`, `reference` (`null` when the method has no note), `openUrl` (InstaPay: only an `https` link on `ipn.eg`; `null` → copy buttons only), `ussd` (Vodafone Cash: the dial code filled with what she owes, in whole pounds; `#` must be sent as `%23`; `null` when nothing is owed), `instructions`, `instructionsIos`, `logoUrl`, `lastUsed`. `instructionsIos` (or `null`) replaces `instructions` on an iPhone, where the USSD dialer flow does not apply: on `vodafone_cash` it says to copy the wallet number and pay from the Vodafone Cash app (MPayVodafoneIos); `null` on the other methods, which read the same on both. **The method she paid with last comes first** (`lastUsed: true`), then the staff order. Texts are in the request's language. No `feePiastres`: YuGo absorbs the transfer fee. `[]` when staff have switched every method off; on a server with the testing API on and none switched on, two test methods. |

Each side:

| Field | Meaning |
|---|---|
| `owedPiastres` | What she owes now, never below zero. **The number the screen is opened to find.** |
| `balancePiastres` | Signed: negative is a credit she is discounted next time. |
| `overduePiastres` | Driver: owed from weeks whose Friday has passed. `0` on the passenger side. |
| `lateFeePiastres` | Late fees inside what she owes. |
| `dueAt` | Driver: the Friday 23:59 that matters now — the one she missed, or this week's. `null` for a passenger. |
| `blocked` | Driver: unpaid past its Friday — no publishing, no new riders. Booked rides continue: **say so**. |
| `suspended` · `suspendedAt` | Suspended for this debt. Show the banner with the amount, **Pay** and **Appeal**. |
| `oldestUnpaidAt` | When the oldest unpaid money was added. A passenger's 14 days run from here (PAY-17): from the day the fee was **charged**, even while it rides on an upcoming booking as a fee line. Riding pays the line at drop-off and clears it; a fee that waits on a ride she doesn't take still ages. |
| `openDisputes` | `[{type, id, bookingId}]`: disputes still waiting for staff that concern **this side's** debt. `type` is `attendance` (she contests a no-show; `id` = the booking), `warning` (she disputes a warning) or `fee_appeal` (an appeal against a fee line). PAY-19: **no debt suspension while any is open.** A dispute on a run she drove does not hold her passenger debt, and the other way round. |
| `suspensionOnHold` | `true` when she would be suspended now (14 days unpaid or over 200 EGP; for a driver, the second Friday) but an open dispute holds it. Show it so nobody is surprised it hasn't happened; it goes ahead once staff decide the dispute. |
| `owedNowPiastres` | Owed now (D5.7 "owed now"; P9.5 "on your next ride"). Driver: the drives with riders already dropped off, plus anything older. |
| `projectedByFridayPiastres` | Driver: owed now plus the fee on every rider still booked this week (Sat → Fri). `null` on the passenger side. |
| `rate` | Driver: `{percent, minPiastres, perRiderPiastres}` frozen on his next drive ("20% of each seat, at least EGP 8 · EGP 17 a rider"); today's settings and `perRiderPiastres: null` when he has no drive ahead. `commissionPercent` and `commissionMinPiastres` repeat `percent` and `minPiastres`. `null` on the passenger side. |
| `lastPayment` | `{amountPiastres, at, status}` of her newest payment on this side, or `null`. |
| `week` | Driver: `{from, to, drives[]}` for this week (Sat → Fri, Cairo). Each drive `{tripId, date, leg (going · return), riders[] (first names), feePiastres, owed}`: `owed` is true once every rider on it was dropped off ("ticked drives are owed now"). A no-show rider pays no fee. `null` on the passenger side. |
| `stopsDrivingAt` | Driver, while overdue: the Friday 23:59 after which driving stops and upcoming drives are cancelled (D5.8). `null` otherwise. |
| `owedOn` | Passenger: `{bookingId, date}` of the ride that carries what she owes (fee line or unpaid rides), for "On your next ride"; `null` when nothing is owed or no ride is booked. `null` on the driver side. Her `owedNowPiastres` includes unpaid rides she owes a driver. |
| `thisMonth[]` | Passenger (P9.5): this calendar month (Cairo), newest first: `{date, bookingId, driverFirstName, kind, commitment (one_ride · every_week), routeLabel ("Rehab → Smart Village"), amountPiastres, status, disputeBy, unpaidRideId, settleDate}` (`unpaidRideId` and `settleDate`, the day it is added to, only on `unpaid_ride`, else `null`). `kind`: `ride` (a ride she paid in cash) · `unpaid_ride` (the driver said she didn't pay, P-41) · `late_cancel` · `no_show` · `late_boarding` (fees). `status`: `paid_cash` · `added_to_next` (rides on her next ride) · `disputable` (she can still say "I paid" or dispute until `disputeBy`) · `on_hold` (YuGo is checking her dispute) · `dropped` (waived, reversed or overturned). `null` on the driver side. |
| `limits` | Passenger: the riding block from settings, `{maxDays, maxPiastres}` (14 days, EGP 200), so the text matches ("not paid within 14 days, or over EGP 200, stops new bookings"). `null` on the driver side. |

🔴 **Overdue (D5.8).** Once a week's Friday passes unpaid: **+10 % once** (`lateFeePiastres`, push
`debt_late_fee_added`), and the hourly sweep sets every trip's `intake` to `PAUSED_FOR_FEE`: a rider asking gets
`409 COMMUTE_NOT_TAKING_REQUESTS`, booked drives go on. Still unpaid at `stopsDrivingAt`: driving stops
(`operation: STOPPED`) and upcoming drives are cancelled. Paying what is overdue reopens `intake` at once.

#### `GET /account/debt/statements` — optional `?side=driver|passenger` (default `driver`), `?weekOf=YYYY-MM-DD`

One week (Saturday → Friday, Cairo) of one side, line by line: `side`, `weekOf` (its Saturday),
`dueAt`, `addedPiastres`, `takenOffPiastres` and `lines[]` — `type` (`commission` · `fee` ·
`late_fee` · `fee_line` add to it; `payment` · `credit` · `coupon` · `write_off` take it down;
`adjustment` either way), signed `amountPiastres`, `balanceAfterPiastres`, `reasonCode` (a stable
code to translate), `bookingId`, `createdAt`.

`weeks[]` is the history (D5.8): that week and the seven before it, newest first, each `{weekOf, from, to, dueAt,
totalPiastres, paidPiastres, status, drives, riders, firstDriveDate, lastDriveDate, payments[]}`. `firstDriveDate` and `lastDriveDate` (`Y-m-d`, or `null` with no drives) are the first and last days he drove riders that week. `status` is `open` (nothing of it paid yet),
`part_paid` or `paid` (payments are applied oldest week first). `payments[]` are the payments sent that week:
`{id, method, at, amountPiastres, status (pending_confirmation · confirmed · part_paid · rejected), reasonCode, note}`.
Ask for older weeks with an earlier `weekOf`.

#### `GET /driver/earnings` — optional `?month=YYYY-MM` (default this month, Cairo), `?cursor=`, `?perPage=` (1–50, default 20)

What he **kept** (D5.9, "October so far · EGP 1,836 · kept from 27 rides"). 🔴 **The YuGo fee is never in this
payload** (it is on `GET /account/debt`). `{ month, keptPiastres, rides, weeks[], pastDrives }`:

| Field | Meaning |
|---|---|
| `keptPiastres` · `rides` | The month's total kept and riders dropped off. Kept = his share of every seat at drop-off, minus a ride reported unpaid (on the day he reported it), plus an unpaid ride when it is collected or YuGo credits it. |
| `weeks[]` | `{from, to, keptPiastres, soFar}` per Sat → Fri week, cut to the month, up to this week; `soFar` marks the week running now. |
| `pastDrives` | `{items[], nextCursor}`: drives with riders dropped off, newest first, `{tripId, date, leg (going · return), riders, keptPiastres}`. Pass `nextCursor` back as `?cursor=` for more; `null` at the end. |

Built from a daily rollup the server recomputes for that driver and day after every ledger change (queued, so
a drop-off shows within seconds). `404` for somebody who is not a driver.

#### `POST /account/debt/payments`

`multipart/form-data`: `side`, `amountPiastres` (at least 100), `paymentMethodId` (an `id` from `paymentMethods`),
optional `reference` (4–64, e.g. the InstaPay transaction number; Vodafone Cash has none) and the required
`receiptImage` (the screenshot: JPEG, PNG or WebP). Answers **201** with the payment `pending_confirmation`.
`409 DEBT_NOTHING_OWED` when that side owes nothing; `422` with `fields.paymentMethodId: ["PAYMENT_METHOD_UNKNOWN"]`
for a method that is not switched on. Rate-limited with the reports.

#### `POST /unpaid-rides/{unpaidRide}/paid` — active, profile complete, passenger only

Her **I paid** on a ride the driver reported unpaid (PUnpaid, P-41). Body optional: `{ "note"?: "…" }` (up to 255
characters); no reason is needed. Send an `Idempotency-Key` (1.12). `201` with the unpaid ride `{id, type: "unpaid_ride",
bookingId, settleBookingId, amountPiastres, status: "ON_HOLD", settleBy, disputedAt, answerBy, decision, decidedAt}`: it
leaves her next ride's amount while YuGo checks, and YuGo answers by `answerBy`. Allowed while `disputeBy` holds (until
the ride it was added to leaves). `422 VALIDATION_FAILED` with `fields.appeal`: `ALREADY_APPEALED` (said once already, or
no longer open) or `APPEAL_WINDOW_CLOSED`. `404` for anyone else's. The older appeal route below still takes it too.

#### `POST /account/debt/entries/{entry}/appeal` — a driver appealing one of his fees

`{ "reason": "..." }` (10–1000 — what happened and what evidence he has). `entry` is a `lines[].id`
of type `fee` on his **driver** side. Once per fee, within **48 hours** of it appearing (SAFE-11).
**201** with `{ id, debtEntryId, status: "pending", createdAt, resolvedAt }`; `422` with
`error.fields.appeal`: `ALREADY_APPEALED` or `APPEAL_WINDOW_CLOSED`. Staff decide; overturned →
the whole fee is credited back (PAY-10). While it waits he cannot be suspended for debt. A
passenger appeals hers on its warning (`POST /account/warnings/{warning}/dispute`).

🧾 **The passenger's "I paid" (P-41)** uses this same endpoint with an **unpaid ride**'s id (from
`unpaid_reported` or the unpaid-report answer). It answers `201` with the unpaid ride (4.7) in `ON_HOLD`: it is taken
off her next ride while staff check, within `fees.unpaid_dispute_answer_days` (2). She gets `unpaid_dispute_decided`:
upheld puts it back on her next ride; overturned removes it, puts a `driver_false_unpaid_report` event on the
driver's record (he can appeal it) and charges him the payment-lie fee. With no ride with that driver within 14 days
the entry becomes her debt to YuGo (ledger type `unpaid_ride`), and the driver is credited.

Driver fees (each told once per act with the total and the 48 hours): cancelling before the trip
by notice `driver_cancel_fee` (PAY-23) · ending a run that set off, 100 % per seat
`driver_ended_trip_fee` (PAY-24, PAY-25) · never came, 50 % `driver_no_show_fee` (PAY-26) · a
passenger left because he was late, 25 % `driver_late_fee` (PAY-29).

🔒 Her own, always. There is no endpoint at any access level that reads another member's debt.

#### `GET /groups/{group}/statement` — optional `?weekOf=YYYY-MM-DD`

One row per journey for the week, plus totals. **Saturday to Friday** — the platform's day bitmask
starts at Saturday and the reference commute runs Sunday to Thursday, so a Monday-start week would
split every working week across two statements.

🔒 **Who sees which rows differs, and it is the query that differs — not a filter you apply.**

| | The driver sees | A passenger sees |
|---|---|---|
| Rows | every passenger's | only her own |
| `passengerFirstName` | the name | `null` |
| `platformFeePiastres` · `driverKeepsPiastres` | both, per row and in the totals | `null` |

A passenger's fellow riders may be on **different prices** after a change, and a statement that
exposed that would turn a lift to work into a negotiation. The fee comes out of the seat price on the driver's side, so
it is not a passenger's business either.

| Row field | Meaning |
|---|---|
| `bookingId` · `tripDate` · `seats` | Which journey. |
| `pricePiastres` | 🔴 What was **agreed**, read from the booking's snapshot — never recomputed from today's price. A driver who raises her price does not retroactively change what somebody already owed. |
| `paymentType` | `cash` or `online`. |
| `paymentStatus` | `NOT_DUE` · `PENDING` · `PAID` · `FAILED` · `REFUNDED` · `DISPUTED` · `WAIVED` (nothing owed: the driver ended her run). Cash becomes `PAID` the moment she is dropped off. |
| `wasNoShow` | Still owed — the seat was held and the car went (decision D18) — but flagged so you can show it differently from an ordinary ride. |

`totals` carries `duePiastres`, `paidPiastres` and `outstandingPiastres` (stated, not left as
subtraction — it is the number the screen is opened to find), plus the driver's `platformFeePiastres`
and `driverKeepsPiastres`.

Cancelled and expired bookings are **absent**, not zero-valued: they are not money, they are things
that did not happen. `404` for a group the caller is not in — and for one that does not exist, so
neither is distinguishable from the other.


## 4.17 Testing (staging only)

For the automated tests. **All of them answer `404`** unless the server has `RAFEEQ_TESTING_API=true`
and is not production. When on, any signed-in account can call them, and each acts only on the
caller's own account and commutes.

#### `POST /testing/demand/build-trips`

Rebuilds the trips riders need now instead of waiting for the 10-minute run. Answers `{trips}`, how many there are.

#### `POST /testing/driver/approve`

Approves the caller's driver application as a reviewer would: every pending verification item,
each car and the application. Optional body `{approvedSeats?, tier?, hasAc?}` sets every car. Left
out, a car already approved **keeps** its approved values; a car never reviewed gets Comfort, AC and
approved seats = its seats (up to the maximum).
Answers `{driverStatus, vehicles[{id, approvedSeats, tier, hasAc, verificationStatus}]}`. The application
must have been sent to review first; otherwise `409 DRIVER_APPLICATION_LOCKED` or
`422 DRIVER_APPLICATION_INCOMPLETE`.

#### `DELETE /testing/account`

Deletes the caller's account the way `DELETE /account` does (commutes archived, seats cancelled,
requests withdrawn, demands cancelled, sessions ended, the number freed), **without** the checks that
block a real deletion. End a live run first with `POST /trips/{trip}/cancel-active`.
Other members still see her past seats and requests in their lists, with `person.publicFirstName: null`,
as after a real `DELETE /account`.

#### `POST /testing/commutes/linked-pair`

Gives the signed-in approved driver a published **linked pair**: a Going commute arriving `08:15` and
its Return leaving `17:00`, Sunday to Thursday from tomorrow. Optional body `{arriveBy?, leaveAt?}`
(`HH:MM`) moves the times, and `passengerUserId?` gets a confirmed seat on the next day of both.
Answers `201` with `{going, return, bookingIds[]}` (two commute-offer shapes). Refusals are the real
ones: an unapproved driver, a car without approved seats, or a clash with his other commutes
(`409 COMMUTE_SCHEDULE_OVERLAP`).

#### `POST /testing/trips/{trip}/departure`

Moves one day of the caller's commute: `{"minutesFromNow": 5}` or `{"departureAt": "<ISO>"}`.
The promised arrival and stop times move by the same amount. Use it for the 90-minute start window,
the 12-hour lock and the late timers. Answers `{tripId, departureAt, promisedArrivalAt, swappedTrip}`.

A commute has one run per day. When another run of the same commute is already on the target day:
- a **scheduled** run there swaps places: it moves to the moved run's old day, at its own time, with its
  bookings; `swappedTrip {tripId, departureAt}` says where it went;
- a **finished** run there (completed, cancelled, expired) moves back to the nearest free earlier day;
- a run there that is **underway** refuses with **`409 TRIP_DAY_TAKEN`** (`fields.tripId`, `tripDate`, `status`).
  Finish or cancel it first.

`swappedTrip` is `null` when the day was free.

#### `POST /testing/trips/{trip}/position`

Puts the car on the commute's **published route**, `metres` (default 1000) before a point, as one fresh location point
from the driver. Body: `{"beforeBookingId": "…"}` (that booking's pickup on this run) **or** `{"lat": …, "lng": …}`,
plus optional `metres`. The run must be started (`409 TRIP_NOT_STARTED`). Answers `{tripId, lat, lng,
metresBeforeTarget}`. Use it for the live-request branch: a pickup the car hasn't reached is reachable; a car past it
answers `already_passed`.

#### `POST /testing/driver/vehicles/{vehicle}/approve` · `POST /testing/driver/vehicles/{vehicle}/reject`

A reviewer's decision on the caller's own **replacement car** (an approved driver's added car, still `pending`).
Approve sets it `APPROVED` with approved seats; then `POST /driver/vehicles/{vehicle}/activate` swaps it in as for a
real approval. Reject takes optional `item` (`vehicle_details` · `vehicle_registration`) and `reason`; her driver
status is unchanged. Both send `driver_item_approved` / `driver_item_rejected` with `vehicleId`. Answers `{id,
verificationStatus, approvedSeats, tier, hasAc, declaredAc, isActive, rejectedItem, rejectionReason}`.
`422 VEHICLE_NOT_ALLOWED` if the car isn't pending or the driver isn't approved.

**Reject also works on an approved car, the active one included** (approved driver only): it becomes `REJECTED`
with `rejectedItem` and `rejectionReason`, `GET /driver/verification` reads `overall: action_required` with
`actionItem.key` = that item, and `GET /driver/vehicles` shows the car as `REJECTED`. Approve still needs a pending car.

Approve takes the reviewer's three values, each optional: `approvedSeats` (the dashboard's range, 3 to 7 today;
default: the seats she typed, up to 7), `tier` (`standard` · `comfort`, default `comfort`) and `hasAc` (default: what
she declared). Outside the range: `422 VALIDATION_FAILED` with `fields.approvedSeats`.

#### `POST /testing/debt/payments/{payment}/confirm` · `POST /testing/debt/payments/{payment}/reject`

Staff's decision on the caller's own "I've paid", made the same way as on the dashboard (the debt goes down on
confirm; nothing changes on reject; the same pushes). Reject takes optional `reasonCode` (default `not_found`),
`note` and, with `amount_short`, `receivedPiastres`: that much comes off and the payment is `part_paid`. Answers the
payment as in `GET /account/debt` → `payments[]`. `409 DEBT_PAYMENT_NOT_PENDING` once it is decided.

#### `POST /testing/trips/{trip}/wait-timers/expire`

`{bookingId}`. Ends her running grace now (the driver of the run only). Answers the timer as
`GET /trips/{trip}/wait-timers` does, with `expiresAt` just past. `404` when there is no running timer.

#### `POST /testing/debt/deadline` · `POST /testing/debt/age`

- **deadline** (`side`, default `driver`): moves the caller's debt lines on that side one week back, then runs the
  weekly debt sweep. Once: the Friday passed (+10% late fee on that week's unpaid commission, rounded down to the
  piastre, overdue; this also works on an account that had a late fee in an earlier run). Twice: the second Friday passed (driving
  suspended, trips stopped with `operationReason: debt_unpaid` and `intake: PAUSED_FOR_FEE`).
- **age** (`days`, `side` default `passenger`): moves the caller's debt lines `days` back, then runs the sweep. Use
  15 days for the passenger booking suspension (`RIDING_SUSPENDED_FOR_DEBT`).

Both answer the side as in `GET /account/debt` (`driver` / `passenger` object).

#### `POST /testing/driver/suspend` · `POST /testing/driver/reinstate`

`{scope: "account" | "vehicle", reason?, vehicleId?}`. As staff would: `account` suspends or reinstates the
caller's account (commutes paused with `account_suspended`); `vehicle` the given car, or the active one
(`vehicle_suspended` / `vehicle_reinstated`). Answers `{accountStatus, vehicle {id, verificationStatus}}`.
`409 MEMBER_NOT_ACTIVE` / `MEMBER_NOT_SUSPENDED` when the account is already in that state.
`scope: "account"` works for **any** account, passenger-only included, despite the `driver/` in the path.
`reinstate` with `scope: "account"` also lifts a permanent ban.

#### `POST /testing/driver/documents/{key}/expiry`

`key` is `licence` or `vehicle_registration`; body `{expiresAt: "YYYY-MM-DD", vehicleId?}`. Sets the date, then
runs that document's "expiring soon" and "expired" checks. A past date stops the licence (`EXPIRED_DOCUMENTS`)
or suspends the car; a date within the warning window sends the warning. Answers `{key, expiresAt}`. For
`vehicle_registration` the date is also the car's `approvalValidUntil` in `GET /driver/vehicles`; a past date
makes the car `SUSPENDED` with `suspensionReason: registration_expired`.

#### `POST /testing/bookings/{booking}/age`

`{days}` (1–60). For a booking the caller rides or drives, on a run that is not under way: moves that day's
departure, the run's start and end, the cancellation and the attendance times `days` back, then reveals due
ratings. Use it for the 7-day rating window and reveal, and the report and dispute windows. It also moves the
booking's rating-prompt and dismissal times, and, since a rating counts from the rated ride's departure, the
"last rating" the weekly `ratingPrompt` rule reads. To force `weekly`, age every booking she has with that driver
in the last 7 days (the rule takes the latest of all of them).

#### `POST /testing/jobs/{name}/run`

Runs one scheduled job now and answers `{job, command, exitCode, output}`. It runs for the whole server, as the
schedule does. `name`: `generate-trips`, `roll-memberships`, `match-demands`, `expire-demands`, `expire-requests`,
`reveal-ratings`, `rating-reminders`, `trip-reminders`, `auto-finish-trips`, `sweep-delays`, `settle-cash`,
`sweep-debts`, `warn-licences`, `stop-licences`, `warn-registrations`, `stop-registrations`, `proposals` (`proposals:remind-and-close`: asks late riders, reminds, closes answers at `answerBy`, applies changes due). Anything else: `404`.

#### `POST /testing/attendance`

`{kind: "no_show" | "late_boarding" | "late_cancel", count}` (1–10). Adds that many past offences to the
caller's history, one per day before today, so the next real one lands on the next rung of the fee ladder.
Answers `{kind, standing, nextRung}`.

#### `POST /testing/reliability/appeals/{appeal}/decide`

`{decision: "approved" | "declined", declineReasonCode?, note?}`. Staff's decision on the caller's own pending
appeal (`appeal.id` from `GET /account/reliability`), made the same way as on the dashboard:

- **approved:** the event stops counting (`counts: false`, `reversedAt`), its fee is credited back
  (`fee.reversed: true`), the score is recomputed, and `appeal_approved` is sent.
- **declined:** `appeal.status: declined` with `declineReasonCode` (`not_enough_evidence` ·
  `evidence_does_not_match` · `within_member_control` · `other`, default `other`), and `appeal_declined` is sent.
  While a round is left, a new 48-hour window opens from the decision and the next appeal needs new evidence
  (`appealRefusal: NEW_EVIDENCE_REQUIRED` until a file is added).
- **`skipEvidence: true`** (with `declined`) attaches a placeholder photo to the event (and its group) as if she
  had added one, so `appealRefusal` is `null` and the second appeal can be sent at once. Decline that one too and
  the event reads `appealsLeft: 0`, `appealRefusal: NO_APPEALS_LEFT` ("No appeals left for this event").

Answers the event as `GET /account/reliability` lists it. `409 APPEAL_NOT_PENDING` once decided; `404` for
somebody else's appeal.

#### `POST /testing/reliability/reset`

Removes every reliability event on the caller (driver and passenger sides), with their appeals and evidence
files, and takes off any fee those events wrote (a credit, so the debt ledger still adds up). The score is
`perfectScore` again. Nothing else changes: a suspension for debt stays until `driver/reinstate`. Answers the
record as `GET /account/reliability` does.

#### `POST /testing/reliability/events/{event}/age`

`{hours}` (1–2400). Moves one of the caller's events back: when it happened and was recorded, its appeals and
their decisions, and its fee line. The appeal window is measured from the new times. 49 hours closes the window
(`appealRefusal: APPEAL_WINDOW_CLOSED`, `appealBy: null`), also after a declined first round. 2400 hours (100
days) takes the event out of the 90-day score; it stays in the list. Answers the event.

#### `POST /testing/reliability/events`

Writes events on the caller: `{kind, cause?, count?, minutesAgo?, grouped?, bookingId?, withFee?, feePercent?}`.

| Field | |
|---|---|
| `kind` | Any documented kind, upper or lower case. Driver kinds need an approved driver (`422`, `fields.kind: DRIVER_NOT_APPROVED`). |
| `cause` | Any documented cause, or leave it out for an event with no cause (the shape of events written before causes existed). |
| `count` | 1–10, default 1. |
| `minutesAgo` | When it happened, default now. The appeal window runs from then. |
| `grouped` | One shared `groupId` for all of them. Default: no group. |
| `bookingId` | A booking on the caller's commute (driver kinds) or her own seat (passenger kinds); fills `person` and the ids. Only with `count: 1`. |
| `withFee` · `feePercent` | A fee line on that booking, `feePercent` (1–100, default 50) of its price. Needs `bookingId` and a kind that carries a fee. |

The weight is the one in force now. Answers `201` with the written events, as `GET /account/reliability` lists
them.

#### `POST /testing/ratings/reports/{report}/decide`

`{decision: "removed" | "kept"}`, on a report the caller made (`id` from `POST /ratings/{rating}/report`). As the
moderator does: **removed** hides the review (it leaves `GET /ratings/about-me` and `meta.byKind`); **kept** closes
the report and the review stays, still with `reportedByMe: true`. Answers `{id, status: "UPHELD" | "DISMISSED",
reviewVisible}`. `409 REVIEW_REPORT_NOT_PENDING` once decided; `404` for somebody else's report.

#### `DELETE /testing/driver/vehicles/{vehicle}`

Removes one of the caller's cars that isn't the active one, whatever its status, with its documents and their
files. Answers `{vehicleId, deleted: true}`. `409 VEHICLE_IS_ACTIVE` for the active car; `409 VEHICLE_IN_USE`
(`fields.commuteIds`) while a draft, published or paused commute still names it; `404` for somebody else's.
Archived commutes don't block it: they keep no car (`vehicle_id` null) once it is deleted.

#### `POST /testing/seat-offers/{offer}/close`

`{ "status": "INELIGIBLE" | "CLOSED" | "TAKEN_BY_OTHER", "closedReason"?: "…" }`. Ends the caller's
**open** offer the way the server would, with the `offer.closed` socket event. Without
`closedReason`: `INELIGIBLE` → `car_passed`, `TAKEN_BY_OTHER` → `seat_taken`, `CLOSED` →
`day_cancelled`. Answers the offer as `GET /seat-offers/{offer}`. `404` for somebody else's,
`409 SEAT_OFFER_CLOSED` if it already ended.

#### `POST /testing/seat-offers/{offer}/widen-now`

No body. Ends a swap's head start now (P-19): the chosen rider's rows of that offer stop being hers alone and
everyone waiting on that day is offered the seat, exactly as the `swaps:widen-offers` sweep does after 60 min.
The caller is the rider who holds the offer or the driver of the trip. Answers the offer as
`GET /seat-offers/{offer}` (`firstToTake: true`). `404` for anybody else's.

#### `POST /testing/attendance/evening-check/run`

No body. Sends the evening check now for the caller's confirmed rides in the next 3 days (as if it were 21:00), and
the driver's `drive_tomorrow` summary for the caller's own trips in that window. Answers `{riders, drivers}`.
The real sweep is `attendance:evening-check` (every 15 min).

#### `POST /testing/trips/{trip}/leave-reminders/run`

No body. Sends `leave_now` now: to the caller's booking on that trip, or, for its driver, to every rider and
`leave_now_driver` to himself. Answers `{riders, driver}`. `404` for a trip the caller is not on.

#### `POST /testing/clock/plate-day`

`{ "bookingId" }`. Treats that booking's ride date as today for the plate (BC-16) for 24 h. The caller's own booking
(as rider or driver). Answers `{bookingId, plateDay: true}`.

#### `POST /testing/debt/entries/{entry}/appeal/decide`

`{ "decision": "upheld" | "overturned" }`. Decides an unpaid ride's "I paid" as staff would (P-41). The caller is its
passenger or driver. Answers the unpaid ride. `409 CONFLICT` when it is not on hold.

#### `POST /testing/swaps/{swap}/age`

No body. Makes a scheduled swap's 16 h pass now: it applies at once, exactly as `swaps:apply-due` would (the leaving
rider's seats free up and the chosen rider is offered them first). Only the driver of the trip. Answers the swap
shape (`status: "APPLIED"`). An applied or undone swap is answered as it is. `404` for anybody else's.

#### `POST /testing/places/build-popular`

Runs the nightly "Popular on YuGo" build now (P-02). Answers `{rows}`, the number of rows kept.

#### `POST /testing/undo/{token}/expire`

Ends the caller's undo window at once (1.13): the side effects it held back go out now, and
`POST /undo/{token}` answers `410 UNDO_EXPIRED` from then on. Answers `{token, expired: true, released}`
(`released` = how many held messages were let go). `404` for somebody else's token.

#### `POST /testing/commute-demands/{demand}/expire`

No body. Moves the caller's **active** saved ride request's `expiresAt` into the past and runs the
`expire-demands` job on it, so it comes back `EXPIRED` the way the nightly sweep leaves it. The job
sends no push or inbox row, so neither does this. Answers the demand as `GET /commute-demands/{demand}`.
Resume it with `PATCH /commute-demands/{demand}` `{paused: false}`: `ACTIVE` with a fresh `expiresAt`.
`404` for somebody else's or a cancelled one; `409 COMMUTE_DEMAND_NOT_EDITABLE` (`fields.status`) if
it is not `ACTIVE`: the job never expires a `PAUSED` one either, so resume it first.

#### `POST /testing/notifications`

`{ "type": "…", "data"?: { … }, "params"?: { … } }`. Writes one inbox row for the caller, and the
push, exactly as the server would. `type` is one of `waitlist_terms_changed` · `seat_offered` ·
`seats_offered_by_driver` · `time_change_received` · `time_change_reminder` ·
`time_change_applied` · `time_change_left` · `booking_cancelled`. `data` keys are
`offerId` · `seatRequestId` · `bookingId` · `changeProposalId` · `commuteId` · `tripId`, and the first
three must be the caller's own (`422` with `fields.data.<key>` otherwise). `params` fills the text
(`name`, `date`, `days`; defaults `Nour`, today, `3`). Answers the notification, or `null` when her
in-app setting for that category is off.

`meta` says where it went: `inboxWritten`, `pushAllowed` (her push setting for that category),
`pushTokens` (her signed-in devices with a push token) and `pushIds` (one push row per token). The push
is sent by the queue worker a moment later; read the outcome with `GET /testing/push-log`.

#### `GET /testing/push-log`

No body → `{ pushProviderConfigured, pushProviderError, devices[], pushes[] }`. `pushProviderError` is
`null`, or the error class when the push provider cannot start (for example missing FCM credentials).
`devices[]`: `id`, `platform`, `deviceModel`, `appVersion`, `hasPushToken`, `pushTokenReadable`
(`false` when the stored token can't be decrypted), `pushTokenEnd` (its last 8 characters, to match
the token the app holds), `lastSeenAt`, `revokedAt`. `pushes[]`: her latest 20 push rows, newest
first, with `id`, `type`, `title`, `createdAt`, `sentAt`, `failedReason` and `state`: `sent` (FCM
accepted it), `failed` (`device_unavailable`, `no_push_provider`, `token_rejected`,
`token_unreadable`, `push_provider_error: …`, or the provider's error) or `queued` (the worker has not
sent it yet). A `token_unreadable` push also clears the token; the app sends a fresh one the next
time it registers the device.

#### `POST /testing/bookings/{booking}/dispute/decide`

`{ "resolution": "upheld" | "overturned" | "refunded", "note"?: "…" }` (`note` up to 255). Staff's
decision on the caller's own **open no-show dispute**, made the same way as on the dashboard: the
fee, the reliability event and `paymentStatus` move as 4.7 says, and `no_show_dispute_decided` is
sent. Answers the booking as `GET /bookings/{booking}`. `409 ATTENDANCE_DISPUTE_NOT_OPEN` when there
is no open no-show dispute on it; `404` if it isn't hers. Reach the no-show with
`POST /testing/trips/{trip}/wait-timers/expire` then `POST /trips/{trip}/no-show`; for a no-show
with a fee, first `POST /testing/attendance` `{kind: "no_show", count: 2}`.

#### `POST /testing/incidents/{incident}/decide`

`{ "status": "UNDER_REVIEW" | "RESOLVED" | "CLOSED", "resolution"?: "…" }` (`resolution` up to 255,
default `Decided by the test run.`). The safety desk's step on the caller's own report, as on the
dashboard: `UNDER_REVIEW` takes it (from `OPEN` or `APPEALED`); `RESOLVED` / `CLOSED` write
`resolution` and `resolvedAt`, open the 48-hour appeal (`appeal.appealableUntil`) and send
`report_resolved` / `report_closed`. Works again after an appeal, so both rounds can be played.
Answers the report as `GET /incidents/{incident}`. `409 INCIDENT_CLOSED` on a report already decided
and not appealed; `404` for somebody else's.

#### `POST /testing/incidents/{incident}/age`

`{ "hours": 1–200 }`. Moves the caller's report's `resolvedAt` back. 49 hours closes the appeal
window (`appeal.appealableUntil: null`). Answers the report.

#### `POST /testing/account/suspension/appeal/decide`

`{ "decision": "upheld" | "overturned", "note"?: "…" }` (`note` up to 255). Staff's decision on the
caller's pending suspension appeal, made the same way as on the dashboard: `overturned` lifts the hold
and sends `account_reinstated`; `upheld` keeps it and opens the second 48-hour window
(`needsNewEvidence: true`). `409 SUSPENSION_APPEAL_NOT_OPEN` when no appeal is pending;
`409 MEMBER_NOT_SUSPENDED` when she is not suspended. Both appeals decided `upheld` gives
`ALREADY_APPEALED` on the next `POST /account/suspension/appeal`.

#### `POST /testing/account/suspension/age`

`{ "hours": 1–200 }`. Moves the caller's hold back: `suspendedAt`, `reviewDueAt`, and each appeal's
`createdAt` and `resolvedAt`. 49 hours closes whichever appeal window is open (`canAppeal: false`,
then `APPEAL_WINDOW_CLOSED`). `409 MEMBER_NOT_SUSPENDED` when she is not suspended.

#### `POST /testing/account/ban`

`{ "reason"?: "…" }` (up to 255). A permanent ban on the caller, as staff make one on the Members page:
`nextStep: RESTRICTED_ACCOUNT`, `suspension.permanent: true`, `PERMANENT_BAN` on appeal, every upcoming
seat cancelled. `409 MEMBER_NOT_ACTIVE` when the account is already on hold. Lift it with
`POST /testing/driver/reinstate` `{scope: "account"}`, or delete the account with `DELETE /testing/account`.

All three answer `{ accountStatus, nextStep, suspension }`: `suspension` is `user.suspension` as
`GET /auth/me` returns it, or `null` once the hold is lifted.

`POST /testing/account/ban` also broadcasts `account.banned`, as a real ban does.

#### `POST /testing/bookings/{booking}/rating-prompt`

`{ "reason": "first_ride" | "weekly" | "unusual", "unusualKind"?: "late" | "ended_early" | "dispute" | "report" }`
(`unusualKind` required with `unusual`). Makes that finished booking of the caller's (`COMPLETED` or
`ENDED_EARLY`, not yet rated, still in the rating window) the one `GET /home` prompts for, with that
reason and kind, until she rates or dismisses it. Answers `{ ratingPrompt }` as on `GET /home`.
`409 BOOKING_NOT_RATEABLE` when it can't be rated.

#### `GET /testing/rating-prompt`

Why `ratingPrompt` on `GET /home` is what it is. Lists the caller's bookings of the last 31 days (and up to a day
ahead), newest first, at most 20. Changes nothing.

```
→ 200 { bookings: [ { bookingId, tripId, driverName, departureAt, status, reason, heldBy, promptedAt,
                      lastWithDriverAt, weeklyFrom } ] }
```

- `reason`: what Home would ask with (`first_ride` · `weekly` · `unusual`), or `null` when held back.
- `heldBy`: `null` when it can be asked, else `not_finished` (not `COMPLETED` / `ENDED_EARLY`), `rated`,
  `dismissed`, `rating_closed` (past the rating window), or `asked_within_week`.
- `lastWithDriverAt`: the latest prompt, dismissal or rated ride (its departure) with that driver on her other
  bookings; `weeklyFrom` is that plus 7 days. Both `null` when there is none.
- Home asks for one booking at a time: the newest that can be asked.

#### `POST /testing/realtime/account-banned`

`{ "activeTripId"?: "01…" | null }`. Broadcasts the same `account.banned` as a real ban to the caller's
`private-user.{id}`, with her latest `caseNumber` (or `null`), and changes nothing else. Without
`activeTripId`, the run she is on now (or `null`); send `null` to force none. `202 { sent: true }`.

#### `GET /testing/safety/auto-share/messages`

The auto-share messages for the caller's latest trip that sent any:
`[{ contactId, liveShareId, channel, to, status, failureReason, url, sentAt }]`, with
`meta: {tripId, tripSessionId}`. `status` is `SENT` or `FAILED`; `url` is the link the contact got
(staging only, where messages are recorded rather than sent). Empty `data` when nothing was sent.

#### `GET /testing/safety/contact-messages`

The "added you as a trusted contact" texts the caller's contacts got, oldest first:
`[{ contactId, channel, to, status, failureReason, text, sentAt }]`. `text` is the message as sent
(staging only).

#### `POST /testing/faults` · `GET /testing/faults` · `DELETE /testing/faults`

The caller's next requests to a path are slow or fail. Only requests carrying **the caller's own
token** are matched, so one test can't break another test or a person using staging.

```
POST /testing/faults
{ "path": "/bookings", "method": "GET", "mode": "delay" | "error",
  "delayMs": 4000, "status": 500, "code": "SERVER_ERROR", "retryAfterSeconds": 30, "count": 1 }
→ 201 { id, path, method, mode, delayMs, status, code, retryAfterSeconds, phone, remaining, expiresAt }
GET    /testing/faults → [ …open rules… ]
DELETE /testing/faults → { cleared }
```

- `path` is a prefix after `/api/v1`, matched on whole segments (`/bookings` matches `/bookings/01J…/cancel`, not `/bookingsx`). `method` optional (any when left out). A `*` segment matches any one segment, for ids you don't know yet: `{ "path": "/incidents/*/evidence", "method": "POST", "mode": "error", "status": 500 }` fails the next photo upload on any of her reports (the photo after an incident report).
- `fields` (optional, `error` only): an object copied into the answer's `error.fields`, each value a string or a list of strings: `"fields": {"phone": "Not this one."}` → `error.fields.phone: ["Not this one."]`. Shown back as `fields` on the rule.
- `delay`: `delayMs` 500–15000, then the real answer. `error`: `status` one of 404, 409, 422, 429, 500, 503; the body is the normal error envelope with `code` (defaults to the status's own code). A `429` carries `Retry-After` (`retryAfterSeconds`, default 30). Every faked answer has the header `X-Testing-Fault: <id>`.
- Used up after `count` matches (1–10), and gone by itself 5 minutes after it was made.
- `/testing/*` and `/auth/*` are never matched, except `/auth/me`, `/auth/otp/request` and `/auth/otp/verify` named exactly. `/auth/me` matches by the caller's token like any other path. The two OTP paths have no token, so the rule matches by **phone**: the caller's own number, or `phone` in the body if it is a test number.
- Refusals: `422 VALIDATION_FAILED` (path, mode, status, delay or count), `409 FAULT_LIMIT_REACHED` (10 open rules), `403 TEST_NUMBER_ONLY`.

#### `POST /testing/faults/by-phone` · `GET /testing/faults/by-phone` · `DELETE /testing/faults/by-phone` (both take `?phone=`)

**No token**, for a signed-out device. The same body as `POST /testing/faults` plus `phone` (test numbers only,
else `403 TEST_NUMBER_ONLY`); same answer. The rule matches a request that carries that number: `phone` in the body
(`/auth/otp/request`), the code's number (`/auth/otp/verify` by `challengeId`), or a token of the account with that
number, so it keeps working once the device signs in (`/auth/me`, then any other path). 10 open rules per number.
`GET` lists that number's open rules; `DELETE` → `{ cleared }`.

```
POST /testing/faults/by-phone
{ "phone": "01055501234", "path": "/auth/otp/request", "mode": "error", "status": 422,
  "code": "AUTH_PHONE_INVALID", "fields": { "phone": "Not this one." } }
```

#### `POST /testing/rate-limit`

`{ path, method?, retryAfterSeconds?, count? }` → `201`, the same rule as `POST /testing/faults` with `mode: error, status: 429, code: TOO_MANY_REQUESTS`. A shortcut; either call does the same.

#### `POST /testing/otp/expire` · `POST /testing/otp/unlock`

**No token.** `{ "phone": "+201055501234" }`. Test numbers only: `+20 10 2000 xxxx` and `+20 10 555x xxxx` (`RAFEEQ_TESTING_PHONE_PREFIXES`); any other number answers `403 TEST_NUMBER_ONLY`.

- `expire` → `{ phone, challengeId, expired: true, expiresAt }`. The last open code for that number is now past its 5 minutes; verifying it answers `401 AUTH_OTP_EXPIRED`. `409 OTP_NOT_REQUESTED` when no code is open.
- `unlock` → `{ phone, attempts: 0, lockedUntil: null, resendAvailableAt: null }`. Clears the wrong-attempt count, the 5-minute lock and the resend wait.

#### `POST /testing/session/revoke`

`{ "refresh": true }` → `{ revoked: 1, sessionId, refreshRevoked }`. The caller's access token stops working at once (next call `401`). `refresh: true` (default) also ends the refresh token, so `POST /auth/session/refresh` answers `401`; `refresh: false` leaves it, so the app can renew silently.

#### `POST /testing/reset`

Deletes the caller's own commutes and their days, requests, bookings, waiting-list places, offers, demands, change proposals, pickup changes, group places, chats, live shares, reports, notifications, debt and reliability events, so every chapter starts clean.

```
{ "keep": ["verification", "vehicles", "contacts"] }   // optional; default ["verification"]
→ 200 { commutes, trips, seatRequests, bookings, waitlist, offers, demands, proposals, pickupChanges,
        groups, vehicles, contacts, liveShares, incidents, conversations, notifications, debtLines,
        reliabilityEvents, warnings, faults, kept: [...], castNameRestored }
```

- On one of the eight cast numbers (`+20 10 2000 0001` … `0008`) it also gives the account its cast name back (Ahmed, Nour, Mariam, Karim, Laila, Salma, Hana, Omar, each "… Story"). `castNameRestored: true` when it had been changed.

- `keep` may name `verification`, `vehicles` (spare cars too), `contacts`, `notifications`, `debt`, `reliability`. Leaving out `verification` removes it.
- Always kept: the account, profile, role, active mode and the **active car**. Spare cars go unless `vehicles` is kept.
- Others' seats on the caller's commutes go with them, with no fee, no reliability event and no push. The caller's seats on someone else's run are freed on that run.
- Lifts a debt suspension once the debt is gone.
- Clears the Home rating-prompt history with every driver: her bookings go, and with them their ratings and prompt and dismissal times. Her next finished ride with the same driver is a `first_ride` again.
- `409 TRIP_IN_PROGRESS` only when a run under way has a real (non-test-number) member aboard with the caller.

#### `POST /testing/seed/past-bookings`

`{ "count": 25, "ending": "COMPLETED" }` → `201 { bookingIds, count }`. Finished bookings for the caller as a passenger, one per day back from yesterday, on a new archived commute (never in Discover) driven by the shared test driver `+201020009999`. `count` 1–60. `paymentStatus`: `PAID` for completed and ended early, `WAIVED` for both exits, `NOT_DUE` otherwise. No reliability events, no debt, no pushes. Left out, `ending` rotates through the seven statuses (`COMPLETED` … `EXITED_DUE_TO_DRIVER_DELAY`, not `DRIVER_CANCELLED_DAY` or `NEVER_STARTED`). Case, spaces and `CANCELED` are accepted (`"canceled by the driver"`, `"exited (driver late)"`, `"never started"`).

| `ending` | Booking | `cancelledReason` | The day |
|---|---|---|---|
| `COMPLETED` · `ENDED_EARLY` · `NO_SHOW` | that status | `null` | completed |
| `CANCELLED_BY_PASSENGER` | `CANCELLED_BY_PASSENGER` | `passenger_cancelled` | completed |
| `CANCELLED_BY_DRIVER` | `CANCELLED_BY_DRIVER` | `removed_by_driver` (he cancelled her seat) | completed |
| `DRIVER_CANCELLED_DAY` (`DAY_CANCELLED`) | `CANCELLED_BY_DRIVER` | `day_cancelled` | cancelled by the driver |
| `EXITED_DUE_TO_DRIVER_DELAY` (`EXITED_DRIVER_LATE`, `DRIVER_LATE`) | `EXITED_DUE_TO_DRIVER_DELAY` | `not_started` (she left, 8 min after departure) | completed |
| `NEVER_STARTED` (`TRIP_EXPIRED`, `DRIVER_NO_SHOW`) | `EXITED_DUE_TO_DRIVER_DELAY` | `trip_expired`, attendance `driver_no_show` | expired, never started |
| `EXPIRED` | `EXPIRED` | `null` | expired |

#### `POST /testing/seat-requests/{seatRequest}/age`

`{ "days": 8 }` (1–60) → `{ id, status, createdAt, decidedAt, expiresAt }`. The caller's own request as a passenger; moves every time on it back. A pending one that `days` takes past its expiry is expired on the spot; `409 REQUEST_STILL_PENDING` when it is pending and `days` would not expire it.

#### `POST /testing/debt/seed` · `POST /testing/credits`

```
POST /testing/debt/seed
{ "side": "driver" | "passenger",
  "kind": "commission" | "fee" | "no_show_fee" | "late_cancel_fee" | "late_fee"
        | "coupon" | "credit" | "payment" | "adjustment" | "write_off",
  "amountPiastres": 11000, "count": 1, "bookingId": "01J…", "disputed": false,
  "direction": "increase" | "decrease", "reasonCode": "…" }
→ 201 { lineIds, side, owedPiastres, balancePiastres, overduePiastres, lateFeePiastres, dueAt, blocked,
        suspended, suspendedAt, oldestUnpaidAt, openDisputes, suspensionOnHold }
```

- Real ledger lines: on the statement, in `GET /account/debt`, on the next ride's fee line, in the sweep. `count` 1–10, one per day back (the last one today). Combine with `debt/age` and `debt/deadline` for overdue, +10 % and suspension.
- `commission` is driver side only (`422`). `side: driver` needs an approved driver (`403 DRIVER_NOT_APPROVED`). `bookingId` must be the caller's upcoming booking (`404`); a passenger's whole balance still rides on her **next** ride, as in real life.
- Each kind writes the ledger line of that `type` with the server's own `reasonCode`: `fee` (driver `driver_cancel`, passenger `no_show`), `late_fee` (driver +10 % `paid_after_friday`, passenger `late_boarding`), `coupon` (`coupon`), `credit` (`staff_credit`), `payment` (`instapay_payment`, "payment received"), `adjustment` (`staff_adjustment`, up by default, `direction: decrease` takes it down), `write_off` (`staff_write_off`; leave out `amountPiastres` to forgive everything owed on that side). `reasonCode` overrides the code. Coupon, credit, payment and write-off take the debt **down** (a negative line; past zero is a credit). They write the statement line only: no `payments[]` or `coupons[]` row. `disputed` only on a line that adds (`422`).
- `disputed: true` opens a dispute on each line, so it never suspends (`openDisputes` lists them).
- `POST /testing/credits` `{ amountPiastres, reason?, side? }` (`amountPiastres` from 1, side defaults to passenger) → `201 { creditId, side, reasonCode, creditPiastres, balancePiastres }`. `reason` is a code (`driver_cancelled`, the default) or any text up to 255 (kept as the note; the line's code is then `staff_credit`). On the passenger side the credit lands on her next upcoming ride as `feeLinePiastres < 0`, `feeLineReason: credit` (the Trips card). `balancePiastres` is signed: a credit is **negative**; `creditPiastres` is the positive credit left after any debt it paid off.

#### `POST /testing/bookings/{booking}/fields`

`{ "paymentStatus": "WAIVED", "cancellationReason": "day_cancelled", "cancelledNote": "…", "pickupLabel": null, "dropoffLabel": null, "feeLinePiastres": -1500, "feeLineReason": "credit" }` → the booking as `GET /bookings/{booking}` returns it. `paymentStatus` in any case (`waived` works; `WAIVED` is what History reads as "No payment due · waived"). `feeLinePiastres` (−500000…500000) sets the fee line on any of her bookings, past ones too (the credit or fee on a History row); `feeLineReason` defaults to `credit` below zero, `no_show` above, `null` at zero. Only the keys sent change. The caller must be the passenger. `cancellationReason` is any value `cancelledReason` can take (the server never sends any other, so an unknown one can't be made); it and `cancelledNote` need a cancelled booking (`409 BOOKING_NOT_CANCELLED`). Labels are shown only on a confirmed booking, as always.

#### `POST /testing/payments/instapay`

`{ "enabled": false }` → `{ enabled }`. Hides YuGo's payment methods from **the caller only**: `GET /account/debt`
answers `paymentMethods: []` for her (the pay-debt steps read "Contact support for the account"), everyone else still
gets them. `{ "enabled": true }` puts it back; `POST /testing/reset` does too.

#### `PUT /testing/content/{key}` · `DELETE /testing/content/{key}`

`key`: `support_contact` or `guidelines` (`community_guidelines` is accepted for it). `PUT { en, ar }` → the page as `GET /content/{key}` returns it. `DELETE` → `{ key, removed, restoredStaffVersion }`: puts back what staff had before the test's first `PUT`; when there was nothing, the page is gone and `GET` answers `404`. The one call not limited to the caller: the page is shared.

#### `POST /testing/trips/{trip}/location/age`

`{ "minutes": 3 }` (1–30) → `{ tripId, recordedAt, ageSeconds, isStale, ignoringNewPointsUntil }`. The driver of a started run, or a confirmed passenger on it. Moves the last position back and **ignores the driver's new points for 60 seconds**, so the app's own GPS doesn't undo it. `isStale` is `ageSeconds` ≥ the 2-minute GPS silence rule. `409 TRIP_NOT_STARTED` before the run starts.

#### `POST /testing/push`

`{ "type": "pickup_change_requested", "data": { "bookingId": "01J…" }, "params": {} }` → `202 { type, sent, tokens }`. A push to the caller's own devices with **no inbox row**. Any notification type; ids in `data` must be the caller's own (`422`). Simulators get no APNs push; Android emulators do.

#### `POST /testing/pickup-requests/{pickupRequest}/expire`

No body → the pickup-change row, now `status: "EXPIRED"`, with both notifications sent as the
every-minute sweep would. The commute's driver or the passenger who asked; anybody else `404`. Only
a `PENDING` or `SUGGESTED_ALTERNATIVE` row, else `409 PICKUP_REQUEST_NOT_PENDING`.

#### `POST /testing/change-proposals/{proposal}/deadline`

No body. Moves every rider's `answerBy` on a `PENDING` proposal to now and runs the close step of
`proposals:remind-and-close`: riders with no answer become `leave` and get `time_change_left`. → the driver's shape.
The driver or a rider who was asked; anybody else `404`. `409 CHANGE_PROPOSAL_NOT_LIVE` when it isn't `PENDING`.

#### `POST /testing/change-proposals/{proposal}/effective`

No body. Applies a `PENDING` proposal now, exactly as the sweep does at 00:00 on `effectiveFrom` (silent riders are
closed first): drives from `effectiveFrom` take the new days and times, leavers' seats are freed and offered, the
waiting list is told. → the driver's shape, `status: "APPLIED"`. Same access and refusal as `/deadline`.

#### `POST /testing/seat-requests/{seatRequest}/expire-now`

Moves her open request's `answerBy` to now and runs the expiry sweep on it (P-14): `EXPIRED`, `endedAt`, and
`seat_request_expired` to the passenger. The caller is the passenger or the driver. `409 SEAT_REQUEST_NOT_PENDING`
when it isn't `PENDING` or `COUNTEROFFERED`.

#### `POST /testing/seat-requests/{seatRequest}/close`

`{ "status": "CLOSED_DATE_PASSED" | "EXPIRED" | "ENDED" }` → `{ id, status, scheduledTripId }`. The passenger or the commute's driver. `409 SEAT_REQUEST_NOT_PENDING` when it is no longer open.

- `CLOSED_DATE_PASSED` closes a one-day request (a `one_ride` request, or a waiting-list place on one day) as if its day passed with no answer, the same way the nightly job does. `422` for a recurring request.
- `EXPIRED` and `ENDED` close any open request (one-day or recurring) with that status, and take it off the waiting list. `endedAt` is set. Use them for the generic "This request ended" card.

#### `PATCH /testing/account/fields`

`{ "gender": null | "woman" | "man" }` → `{ id, gender }`. `null` means "not set": every read of the account then shows `gender: null`, and a seat request on a women-only commute answers `403 SEAT_REQUEST_WOMEN_ONLY` with `error.fields.reason: ["GENDER_NOT_SET"]`, so the app asks "Tell us your gender". It is stored as the old `prefer_not_to_say`, because a finished profile cannot hold no gender. `PUT /account/profile/basic` puts it back.

#### `POST /testing/commutes/{commute}/pause/apply-now`

Runs the pause's apply step (D-29) for this trip's two directions **now**, whatever `pausedFrom` says: `operation`
becomes `PAUSED` and the bookings from `pausedFrom` on are freed. Answers `{ id, applied, intake, operation, pausedFrom }`.
Schedule the pause first with `POST /commutes/{commute}/pause`. Replaces the old gender-check pause calls.

#### `POST /testing/trips/{trip}/cancel-by-platform`

`{ "reason": "Road closed" }` → `{ id, status: "CANCELLED", cancelledBy: "PLATFORM", cancelledReason, bookingsCancelled }`. Staff call the day off. The driver of the run or a passenger with a booking on it; only a run that has not started (`409 TRIP_NOT_CANCELLABLE`). The driver's History row has `cancelledBy: "PLATFORM"`; each booking becomes `CANCELLED_BY_DRIVER` with `cancelledReason: "cancelled_by_platform"`, and each passenger gets `trip_day_cancelled_by_platform`. No fee and no reliability event for the driver.

#### `POST /testing/driver/application/state`

`{ "state": "action_required", "item": "driving_licence", "reason": "Blurry photo", "count": 3 }` → what `GET /driver/verification` returns. Wipes the caller's driver application (ID, selfie, licence, car) and builds it again in that state, through the real submit and review steps:

- `not_started` · `in_progress` (`count` 1–4 items filled in, default 2; the ID and selfie come approved, so `completed` is at most 2) · `ready_to_submit` (all five in, not sent) · `submitted` or `under_review` (the same: sent, `overall: "under_review"`) · `action_required`.
- `action_required` takes `item`: `government_id` · `selfie` · `driving_licence` · `vehicle_registration` · `vehicle_details` · `application` (default). Staff always give a reason, so one is always set; `reason` left out uses a default.
- `409 CONFLICT` when the caller already has commutes. Use a fresh test account.

#### `POST /testing/driver/blocker` · `DELETE /testing/driver/blocker`

`{ "kind": "under_age" | "generic" }` → what `GET /driver/eligibility` returns. `under_age` sets her date of birth to one month short of the minimum age (`below_minimum_age`). `generic` adds a blocker with `reason: "not_eligible"`, `nextStep: "CONTACT_SUPPORT"`. `DELETE` removes both and puts the date of birth back.

Cancel Active Trip needs no testing call: the real `POST /trips/{trip}/cancel-active` on a started
test run gives `active_trip_cancelled`. Check one in first (`POST /trips/{trip}/check-in`) to get
`wasAboard: true`. A cleared waiting list needs none either: publish → waitlist someone → propose an
`all_future_on_this_weekday` change → every rider accepts.

---

## 4.18 Content (Help & legal)

The texts staff write on the dashboard's **Content** page. **Public**: no token needed, so Terms and Privacy open from the Phone screen.

`GET /content/{key}` — `key` is one of `help`, `help_verification`, `help_contributions`, `help_cancellations`, `support_contact`, `terms`, `privacy`, `guidelines`, and the short help topics `help_seat_requests`, `help_price`, `help_cancel_ride`, `help_missed_pickups`, `help_ratings` (passenger) and `help_driver_fee`, `help_cancel_drive`, `help_no_show`, `help_reliability` (driver; `help_ratings` and `help_reliability` suit both). Each topic is a title line, a blank line and `- ` bullets, in plain text. Staff can edit every one on the dashboard; the first text comes from the app's rules (fees, windows, ladders). `404` until a text is written.

```json
{
  "success": true,
  "data": {
    "key": "support_contact",
    "version": 3,
    "ar": "واتساب من 6 الصبح لـ 10 بالليل.",
    "en": "WhatsApp, 06:00–22:00.",
    "updatedAt": "2026-11-13T14:02:11+00:00"
  }
}
```

- Both languages come back; show the one the app is in. Plain text with line breaks — render it as text, never as HTML.
- `version` goes up by one on every save. Cache the text and refetch when you open the screen; if `version` changed, the text did.
- `404 NOT_FOUND` until staff have written that text, also while both languages are empty (and for any other `key`). Show your built-in fallback, or hide the button (guidelines).

`GET /support/contact` — the support card, from the dashboard's **Settings → Support contact**. Readable by a banned member.

```json
{ "email": "sahla.aao007@gmail.com",
  "workingHours": { "en": "Sun–Thu, 9:00–18:00", "ar": "…" },
  "responseTime": { "en": "We reply within a day", "ar": "…" },
  "chat": { "open": true, "opensAt": "09:00", "closesAt": "21:00",
            "nextOpenAt": "2026-11-28T07:00:00+00:00", "timezone": "Africa/Cairo" } }
```

Any field except `chat` may be `null` (a language inside may be `null` too): hide that line. `chat` is the support chat's hours (4.20): show "We're online" or "Back at 09:00" on the button that opens it.

## 4.20 Support chat

The member writes to YuGo support from the app; staff answer from the dashboard's **Support chat**
page. Signed-in (token), and **open to a suspended or banned member** too. One conversation at a
time: when staff close it, her next message starts a new one.

`GET /support/chat?before={messageId}` — her conversation (the open one, else the last closed one as
history), the newest 30 messages **oldest first**, and the hours. Page back with `before` = the id of
the oldest message you have, while `hasMore` is `true`.

```json
{
  "conversation": { "id": "01J…", "status": "open", "closedAt": null, "unread": 1 },
  "messages": [
    { "id": "01J…", "sender": "member", "mine": true, "staffName": null,
      "body": "My driver didn't come today.", "hasImage": false, "context": "trip", "readAt": "2026-11-28T09:02:11+00:00",
      "sentAt": "2026-11-28T09:01:40+00:00" },
    { "id": "01J…", "sender": "staff", "mine": false, "staffName": "Mona",
      "body": "Sorry about that — checking now.", "hasImage": false, "context": null, "readAt": null,
      "sentAt": "2026-11-28T09:03:05+00:00" }
  ],
  "hasMore": false,
  "availability": { "open": true, "opensAt": "09:00", "closesAt": "21:00",
                    "nextOpenAt": "2026-11-28T09:05:00+00:00", "timezone": "Africa/Cairo" },
  "expectedReplyMinutes": 60
}
```

- `conversation` is `null` until she writes for the first time: show an empty chat with the hours.
- `sender`: `member` (hers) · `staff` (with `staffName`, a first name only) · `system` (the out-of-hours auto-reply — show it centred, not as a person).
- `readAt`: on her messages, when staff read them ("Seen"); on staff messages, when she read them.
- `unread`: staff and system messages she has not read — the badge on the chat button.
- `expectedReplyMinutes`: from the dashboard's settings, for "a person answers, usually within an hour" (A-10).
- `hasImage`: she sent a photo with it. There is no endpoint to download it back; keep the local copy to show it.
- `context`: what she was asking about when she sent it, or `null`.

`POST /support/chat/messages` `{ "body"?, "image"?, "context"? }` → **201** with the message, same shape as above. Opens a conversation when she has none open. Outside the hours the message is still taken, and a `system` auto-reply follows (once per quiet spell), on the socket and in `GET`. `429 TOO_MANY_REQUESTS` past 30 messages a minute.

- One of `body` (up to 2000 characters) or `image` is required. `body` is `null` on a photo with no text.
- `image`: one JPEG, PNG or WebP up to 8 MB, sent as `multipart/form-data`.
- `context` (up to 120 characters): the screen it came from, which staff see beside the message. Opened from a
  refused item with `talkToUs` (D-09), send that item, e.g. `verification:driving_licence`.

`POST /support/chat/read` → `{ "read": 2 }` — call when the chat screen is open; it marks every staff and system message as read.

Replies arrive live as **`support.message`** on `private-user.{userId}` (6.2), and as a **`support_reply`** notification (4.14) when the app is closed.

## 4.19 App version (update prompts)

Staff set, per store, the **latest** version, the **minimum** still allowed, the **store link** and a
**force update** switch, on the dashboard's **App versions** page. **Public**: call it on every
launch, before sign-in.

`GET /app/version?platform=ios&version=1.3.0` — `platform` is `ios` or `android` (required);
`version` is this install's version (a build suffix like `1.3.0+45` is ignored).

```json
{
  "success": true,
  "data": {
    "platform": "ios",
    "configured": true,
    "currentVersion": "1.3.0",
    "latestVersion": "1.4.0",
    "minimumVersion": "1.2.0",
    "forceUpdate": false,
    "updateRequired": false,
    "updateAvailable": true,
    "storeUrl": "https://apps.apple.com/app/id0000000000",
    "releaseNotes": "Faster search and a new trip screen."
  }
}
```

| `updateRequired` | `updateAvailable` | Show |
|---|---|---|
| `true` | `true` | **Blocking** update screen with one button to `storeUrl`. No way past it. |
| `false` | `true` | A dismissible "new version" prompt with `releaseNotes`; remember the dismissal per version. |
| `false` | `false` | Nothing. |

- `updateRequired` is `true` when `version` is below `minimumVersion`, or below `latestVersion` while `forceUpdate` is on.
- Versions compare **as numbers, part by part**: `1.10.0` is newer than `1.9.0`. Do the same if you compare on the device.
- `configured: false` (and every other field `null`) until staff set this store: carry on as normal.
- Without `version`, the policy still comes back and both flags are `false`.
- `releaseNotes` follows `Accept-Language`, falling back to the other language; `null` when staff wrote none.
- Also send `X-App-Platform` / `X-App-Version` on every request (1.4.1): then any call from a version that must update answers `426 APP_UPDATE_REQUIRED`, and you show this same blocking screen.
- `422 VALIDATION_FAILED` for a missing or unknown `platform`.

The **`app_update`** notification (4.14) announces a new version to members on an older one; its `data` carries `platform`, `version`, `storeUrl`, `minimumVersion` and `forceUpdate`.

## 5. The one shape every feature shares

Every other response shape is documented in the chapter that returns it. This one is not, because it
belongs to no single feature: it is how **one member appears to another**, and it comes back from
search, member lists, request reviews, attendance rows and wait timers alike.

It is also where most of the privacy rules land, which is the other reason it is described once —
a second copy is a second chance for one of them to be written down slightly wrong.

### 5.1 `person` — how one member appears to another

Used on match results, member lists, request reviews, attendance rows and wait timers. Three
screens showed the same handful of facts, so they come from one place and cannot drift.

| Field | Meaning |
|---|---|
| `publicFirstName` | 🔒 **The only name you ever receive about somebody else.** There is no endpoint that returns a full name, a phone number, an email or a gender of another member. Gender especially: a women-only commute would otherwise be a way to read somebody's gender off a member list. |
| `trustLevel` | `0`–`4`. How many verification levels are approved. |
| `verifiedLevels[]` | **Which** levels, by name (`government_id`, `selfie`, `organization`, `phone`). A level of 2 does not say which two, so a client given only the number has to guess — and guesses wrong the moment the levels are reordered. **Expired levels are excluded.** |
| `sameOrganisation` | 🔴 **A comparison, never a disclosure.** `true` means you and this person have the same **verified** workplace or university. The employer is never named: a badge naming it would tell every passenger where a driver works, which is most of what somebody needs to wait outside it. Both sides must be verified — an unverified org is a text field somebody typed. |
| `rating` | `null` **until ratings exist (Phase 10)**. Null is the honest answer: a driver who has not been rated has no rating, and 0 would show a new driver a zero-star badge nobody earned. **Do not render 0.** |
| `ratingCount` | How many ratings `rating` is the mean of — the "(210)" beside the stars (DISCOVER-4). Counted by the same rules as the mean (revealed, completed rides, not taken down), so it is `0` exactly when `rating` is `null`. |
| `completedTrips` | Completed journeys in the relevant role. |
| `onTimeRate` | `0`–`100`, or `null` until computed. Same rule: show a dash. 🔴 **For a driver this now measures two things**: that she set off within 10 minutes of the departure **and**, where the day carries a promised arrival, that she arrived within **5 minutes** of it. A day with no promise is judged on departure alone — no promise, no breach. For a passenger it is still `null`: nothing computes passenger punctuality yet, and v3 requires the two be calculated separately. |

## 6. Realtime

Decision D6: **Laravel Reverb** over WebSockets, Pusher protocol.

Auth endpoint for every channel below: `POST /broadcasting/auth` with your **bearer token** (not a
session cookie). Authorisation is checked **per subscription**, and there is no second check
afterwards — once you are subscribed, every event on that channel reaches you.

### 6.1 The live position — `private-trip.{tripSessionId}`

| | |
|---|---|
| Channel | `private-trip.{tripSessionId}` — the **session** id from `GET /trips/{trip}`, not the trip id |
| Event | `location.updated` |
| Payload | `{lat, lng, recordedAt, accuracyMeters, speedKmh, heading}` |

🔒 **Only while the run is underway.** A subscription that outlived the journey would keep a socket
open onto positions pushed after everybody got out. You will be refused if you are not the driver or
do not hold a live booking on that day.

The payload is **the position and nothing else** — no passenger list, no names, no booking ids. A
channel payload is the easiest thing in a system to end up logged by a proxy.

**Always implement the polling fallback** (`GET /trips/{trip}/location`). The situation a live map
is for — a bad connection at a bus stop — is the same situation where a socket does not open.

**Listen instead of polling.** Move the car on every `location.updated` (glide between points, turn the
icon to `heading`). Her pickup time arrives on her own channel as `trip.pickup_eta` (6.2). Keep the
15 s `GET /trips/{trip}/location` only while the socket is down, and use it once on open to draw
`carToPickupPolyline`.

### 6.2 The seat race — `private-occurrence.{scheduledTripId}` and `private-user.{userId}`

🔴 **Four events, and every one of them carries an `id` you must deduplicate on.** The server writes
each event into a table inside the same transaction as the fact it describes, and a separate pass
sends it. That is what guarantees you are never told about something that did not happen — and the
price of it is that a crash mid-send can deliver the **same event twice**. Keep the last few hundred
ids you have seen and drop a repeat. This is a requirement, not a suggestion.

Every message has the same envelope:

```json
{ "id": "01JB...", "type": "seat.opened", "occurredAt": "2026-10-23T05:12:44+00:00", "payload": { } }
```

| Event | Channel | Payload | What it means |
|---|---|---|---|
| `seat.opened` | `private-occurrence.{scheduledTripId}` | `{occurrenceId, commuteId, seatCount, releaseEventId}` | A seat came free on this day and **everybody waiting was offered it at once**. Refresh `GET /seat-offers`. The `releaseEventId` is also on every offer the release produced, so you can tie an offer to the opening it came from. |
| `offer.accepted` | `private-occurrence.{scheduledTripId}` | `{occurrenceId, offerId, releaseEventId, seatsRemaining}` | Somebody took it. `seatsRemaining` is the live figure read under the seat lock. |
| `offer.closed` | `private-user.{userId}` | `{offerId, seatRequestId, occurrenceId, reason, closedReason, stillWaiting}` (`seatRequestId` is the request behind the offer, for Leave the list) | **Your** offer is no longer live. `reason` is the offer's new status (`taken_by_other` · `ineligible` · `closed`), `closedReason` the code as on `GET /seat-offers`. Sent when somebody was quicker, when the car passed her pickup, when the day was cancelled or the run stopped, and when she left the waiting list. A pause, a deleted commute or a driver withdrawing changes `GET /seat-offers` but is **not** broadcast yet. |
| `booking.cancelled` | `private-occurrence.{scheduledTripId}` | `{occurrenceId, bookingId, status, seatsReleased}` | A confirmed seat ended. `status` distinguishes `cancelled_by_passenger` from `cancelled_by_driver`. |

🔒 **Who may subscribe to `private-occurrence.{scheduledTripId}`:** the driver, anybody holding a
live booking on that day, **or anybody whose seat request for that day is still waiting** —
waitlisted, pending or counteroffered. That last group is wider than the trip channel above and
deliberately so: a woman waiting for a seat has no booking at all, and she is exactly who a
"seat opened" exists for. A cancelled booking, an expired request or a guessed id is refused.

🔒 **`private-user.{userId}` is yours and nobody else's.** It carries news about you alone, which is
why `offer.closed` goes there rather than onto the day's channel: putting it on the day would tell
everybody on the commute which of them lost.

**These are not the only notifications.** Everything else — a new seat request, a counteroffer, an
approval, a pickup arrival, a change proposal, an SOS — reaches you through `GET /notifications`
(4.14) and is **not** on the socket yet. Nothing is lost; it is simply not live. Poll the inbox.

⚠️ **The seat-race events have not been run against a live broker.** Their channel authorisation is
proven by automated assertions against the real `POST /broadcasting/auth` path, but only the chat
events in 6.3 have been sent through a running Reverb. Coordinate with us before you build against them.

#### `card.updated` — `private-user.{userId}`

`{ kind, id }` (`kind` as in `homeCard.kind`: `booking` · `seat_request` · `seat_offer` · …) whenever one of
your cards changes state (1.15). Sent after the change commits (a rolled-back change sends nothing), within a
second or two, and held back during an undo window. Deduplicate on the message `id` as for every event here.
Refetch that card's section, or Home with its ETag.

### 6.3 Chat — `private-user.{userId}`

Subscribe once after sign-in, using `user.id` from `GET /auth/me`. Every event reaches only the person
they are for, on the same channel and envelope as `offer.closed`. There is no channel per thread.

| Event | Who gets it | Payload |
|---|---|---|
| `chat.message` | The receiver, never the sender | `{bookingId, seatRequestId, message}`. One of the two ids is `null`. `message` has the same fields as `GET .../messages`, and `mine` is always `false`. |
| `chat.read` | The person who wrote the messages | `{bookingId, seatRequestId, readAt}`. Every message you wrote in that thread is now read. |
| `chat.event` | Both people on the booking | `{bookingId, seatRequestId: null, event: {event, at}}`. A ride moment just happened (`driver_arrived`, `picked_up`, `ride_completed`). The same item that `meta.events` will now return. |
| `account.banned` | The member just banned | `{caseNumber, permanent: true, activeTripId}`. Open the hold screen now, or when `activeTripId` is not `null`, once that run ends. The Pusher frame's `event` is exactly `account.banned` (no dot, no class name) and its `data` is the envelope, as a JSON string to decode. |
| `trip.pickup_eta` | Each confirmed passenger of the run, while her pickup is still ahead | `{tripId, tripSessionId, bookingId, pickupEtaAt, stopsBeforeYou}`. Sent after each batch of positions that moves the car (at most one every few seconds per run). The same `pickupEtaAt` and `stopsBeforeYou` as `GET /trips/{trip}/location`. `pickupEtaAt` is `null` and `stopsBeforeYou` is `0` once the driver is at her pickup. |
| `support.message` | The member, when staff reply in her support chat (or the out-of-hours auto-reply) | `{conversationId, message}` — `message` has the same fields as `GET /support/chat` `messages`. Append it, and call `POST /support/chat/read` if the chat is on screen. |
| `chat.typing` | The other person in the thread | `{bookingId, seatRequestId}`. They are typing. Sent straight to the socket, not through the queue. Show the typing bubble for that thread, and hide it after 5 seconds with no new `chat.typing` or when their `chat.message` arrives. |

```json
{
  "id": "01m6vaqw84pbj9dggp6pfq217g",
  "type": "chat.message",
  "occurredAt": "2026-09-26T05:00:00+00:00",
  "payload": {
    "bookingId": null,
    "seatRequestId": "01m6vaqqyt88gvhkymy2fq86ch",
    "message": {
      "id": "01m6vaqw84pbj9dggp6pfq217g",
      "mine": false,
      "body": "أنا عند البوابة ٢",
      "containsContactInfo": false,
      "readAt": null,
      "sentAt": "2026-09-26T05:00:00+00:00"
    }
  }
}
```

**What the app does:**

- **`chat.message` for the thread on screen:** add it, skipping a `message.id` you already have, then
  call `GET .../messages?perPage=1`. The socket does not mark anything read; that `GET` does, and it
  is what sends the other person their `chat.read`.
- **`chat.message` for any other thread:** ignore it. The `chat_message` notification (4.14) still
  goes out for every message, so keep muting it while the thread is open.
- **`chat.read` for the thread on screen:** set `readAt` on your messages that don't have one.
- **The socket reconnects, or the app comes back to the foreground:** refetch the open thread. Events
  sent while you were disconnected are not replayed.
- **The socket is down:** poll `GET .../messages` while a thread is open. The API is the source of
  truth, and the socket only makes it faster.

Your own message comes back in the `201`, not on the socket, so a second phone signed in to the same
account sees it only on its next fetch. A thread closing is not on the socket either: read
`meta.canSend` when you fetch, and handle `409 CHAT_NOT_OPEN` when you send.

Messages arrive through the queue, so idle delivery can take up to the worker's `--sleep` (3 seconds
in `deploy/systemd/rafeeq-queue.service`).

---

## 7. Not available yet

Nothing below exists. Build the screen shells if you like, but there is no endpoint.

| Area | Screens | Phase | What is missing |
|---|---|---|---|
| **Payments and wallet** | 34, group `payments` tab | **8** | **In progress.** Cash is now recorded (`paymentStatus` → `PAID`, see 4.7) and the driver's fee debt is tracked, with a publishing cap. Still to come: the driver's balance screen, the group's weekly statement, then — once a payment provider is chosen — payment methods, online capture, payouts and refunds. Cancellation fees wait on the cancellation policy. |
| **Driver cancelling one day** | 43, 45, 46 | **9** | A driver cancelling a single day and the backup search that follows. **Blocked on an open decision** — refunds and reliability, section 8 #3. Route deviation itself is now detected and reported (see `deviationDetectedAt`); the ops ALERT it should trigger needs Phase 12/13. |
| **Public trust tier** | badge on 12 and 21 | **10** | 🔴 **Ratings and reviews are both done** — section 4.13. Rating, the double-blind reveal, the review list on a commute, "what was said about me", reporting an abusive review and the `minRating` search filter are all live, and the `rating` in every public summary carries a number once a rating is revealed. The only piece left is the **public trust tier** (`new` / `trusted` / `highly_trusted`), which needs a product decision on its thresholds. The score behind it is deliberately internal and will never be returned. |
| **Auto-share trips** | 26 | **12** | ✅ `PUT /safety/auto-share`, shown when `meta.autoShareAvailable` is `true` (4.12). Delivery is by SMS through the OTP gateway. |
| **Night escort mode** | none | **13** | Not a mobile feature at all, and this corrects an earlier line in this file. It is a **corridor-level night window armed by the ops team** (or automatically, 9pm–5am) with staff monitoring — a dashboard control, not something an app shows or calls. There will be no endpoint for it. |
| **Push delivery** | all | **12** | ✅ **Live on staging (FCM, 2026-11-11).** Send the FCM token as `device.pushToken`; route taps on `data.type` (4.14). iPhone also needs the APNs key in Firebase. |

---

## 8. Open questions that could change this contract

Do not design around either side of these. Ask before you build the screen.

| # | Question | Affects |
|---|---|---|
| 1 | ~~**Which way does the platform fee go, and what is the rate?**~~ ✅ **Decided (D-03):** taken out of the seat price, `max(round(rate × seat), minimum)`, 20% and at least EGP 8 by default, changeable by operations (see 4.7). | 12, 24, all money |
| 2 | ~~**`firstName` + `lastName`, or one `fullName`?**~~ ✅ **Closed 2026-10-16: send either.** The endpoint now accepts `firstName` + `lastName` **or** `fullName`, so build the two-field screen the design draws and keep any existing `fullName` client working. *(This was briefly recorded as "one `fullName`" on the strength of F02's prose; reading the actual prototype markup showed two real inputs, `L_firstName` and `L_lastName`, so the design won and the server now takes both.)* `lastName` is optional — a single name is valid. | 7 |
| 3 | ~~**A single day cancelled by the driver**~~ ✅ **Decided and built 2026-10-06:** `/trips/{trip}/cancel` (removed 2026-11-29) (4.9). | 23, 46 |
| 4 | **"5 min late" as a third declared attendance state.** Screen 36 has the button; the model has `coming`/`away` only. It is also exactly what a wait timer exists to act on. | 36, 41 |
| 5 | **`Seat belts (all seats)`** is not modelled anywhere, and **`Air conditioning`** is per commute, not per vehicle as screen 31 has it. | 31 |
| 6 | **Attendance cut-off**: screen 20 says a fixed 9 PM; the implementation uses two hours before departure. Two different models. | 20, 36 |
| 7 | **The group `calendar` tab** is designed but was never built in the prototype. | 20 |
| 8 | **Role switching** (passenger ⇄ driver) on screen 21 needs a product decision. | 21 |
| 9 | ~~**Waitlist copy**~~ Answered in 4.7: a freed seat is offered to everybody eligible automatically and the first acceptance wins. Screen 20's text is right. | 20 |

---

## 9. Change log

Newest first. **This file is updated with every new endpoint and every phase completed**, and
`tests/Feature/MobileApiGuideTest.php` fails the build if it drifts: every endpoint named here must
exist, and every live endpoint must be named here.

| Date | Change |
|---|---|
| 2026-12-04 | 🚗 **A waiting trip opens on verification even when the car has no AC.** A trip saved with the AC rule before the car was approved now goes live on `driver_verified` with AC off, instead of staying `AWAITING_VERIFICATION`. |
| 2026-12-04 | 🏠 **Driver Home in a fixed order (H2 → H17).** `GET /driver/home` adds **`drive`** (the drive slot, with `destinationLabel` and its `card`, and `label: stopped` with `stopped {reason, sinceLocal}` for a stopped trip) and **`needsYou {count, items[]}`** (up to 2, an ended paper first, request rows with their trip). `paper_expired` now ranks first among the needs-you cards. `nextRun.cantCome[]` lists every rider who can't come, also those who said so before the day. `upNext` is unchanged. |
| 2026-12-02 | 🕒 **A trip whenever the driver wants (owner).** No endpoint or field added. 🔴 No notice before the first drive: a trip published today drives today (`firstTrips` can start today; `firstTripSkipped` and riders-need `tooSoon` are always `null`). Riders may ask right up to the trip's departure (`booking.late_request_cutoff_minutes` 0; was 30 before her pickup). 🔴 **Start drive opens at the departure time** (`trip.start_window_minutes` 0; was 90 min before): `canStart` is `false` and `startOpensAt` equals the departure until then. A trip nobody booked can be started any time later that day and is not expired; `startDeadlines` is `null` for it. With a booked rider the not-started ladder is unchanged. |
| 2026-12-02 | 📨 **Codes through Akedly.** Production sends the sign-in code through Akedly (WhatsApp first, SMS as the fallback). No field or endpoint changed. `POST /auth/otp/request` can also answer `429 TOO_MANY_REQUESTS` with `Retry-After` when Akedly limits the number, and `503 AUTH_OTP_DELIVERY_FAILED` when it refuses or is down. Copy should say WhatsApp or SMS. |
| 2026-12-02 | 💵 **Cash ticks.** `POST /trips/{trip}/cash` on a rider who did not ride answers `409 CASH_NOT_TICKABLE` (was `BOOKING_NOT_CANCELLABLE`). Ticking a ride he reported unpaid settles it and takes it off her next ride; unticking reopens it. |
| 2026-12-02 | ⚡ **Ride-day nudges.** The passenger's private channel gets `card.updated` `{kind: booking, id}` at the run's start, when its status moves (en route, in progress, cancelled), at the driver's arrival, at her check-in or no-show, at her drop-off or early exit, and when the run completes. Her Home's ETag changes with each, so a refetch always answers new data. |
| 2026-12-01 | 💸 **"I paid" on an unpaid ride (I · P-41).** **New `POST /unpaid-rides/{unpaidRide}/paid`**: no reason needed (optional `note`), `Idempotency-Key`, `201` with the ride `ON_HOLD`; refused after `disputeBy` (`APPEAL_WINDOW_CLOSED`), now on the older appeal route too. iOS `aps.category` is set on `time_change_received` and `time_change_reminder`. |
| 2026-12-01 | 💬 **Chat thread lines (J · PChatQuick, TChat).** Booking threads' `meta.events` add `ride_started` (both sides) and, on the driver's side, `riders_in {event, at, firstNames[]}`; both are pushed on the socket (`chat.event`). |
| 2026-12-01 | 🔁 **Changing plans and payments, passenger (I · P-31, P-32, P-41).** `GET /change-proposals/{proposal}` adds `myPickup.label` and `pricePiastres`. Her `GET /bookings/{booking}` adds `timeChange`, `unpaid`, `seatMove`, and `vehicle.untilDate` / `vehicle.nextVehicle`; the booking card has the reasons `unpaid_reported` and `new_car`. `GET /home` `upNext` sends the kinds `change_proposal` and `unpaid_entry`. `GET /account/debt` `thisMonth[]` adds `unpaidRideId` and `settleDate`. The `vehicle_changing` push's `bookingId` / `fromDate` are her first ride in the new car. Times in the leave-now, evening-check and drive-tomorrow pushes read "6:27 AM" / "6:27 ص". |
| 2026-12-01 | 💬 **Chat header (J).** `GET /bookings/{booking}/messages` adds `meta.live {phase, etaMinutes, pickupLabel, pickupLocal}` while the ride is today and under way (`null` otherwise), the same for both sides. Quick replies write times as "6:27 AM" / "6:27 ص" (`see_you_at` read "06:27"). |
| 2026-12-01 | 📱 **Live Activity (A-05 · J).** 🔴 `POST /bookings/{booking}/live-activity` and `POST /trips/{trip}/live-activity` take `fcmToken`, **required on iOS**: FCM sends to the device's FCM token with the activity token as `apns.live_activity_token` (it used the activity token for both, which FCM rejects). Her content adds `progressPercent` (the same value as Home's `nextJourney.live.progressPercent`). The driver's `stops[]` add `shortLabel` everywhere they go out (Live Activity, `GET /driver/home` `nextRun.stops`, the plan, `GET /trips/{trip}`), and his content's `nextStop` too. |
| 2026-12-01 | 🐞 **Ride-day fixes (F).** `etaMinutes` on `GET /trips/{trip}` `nextStop` and `GET /driver/home` `nextRun.live.nextStop` is `null` until the car's first GPS point (it read `0`). `GET /driver/home` `nextRun.stops[].done` and `GET /driver/trips/{trip}/plan` `stops[].done` follow each stop as it is done (they stayed as first read). The start stop is done once the run starts, in all three. |
| 2026-12-01 | ❓ **Help topics (M6 · H).** `GET /content/{key}` takes 9 new keys: `help_seat_requests`, `help_price`, `help_cancel_ride`, `help_missed_pickups`, `help_ratings`, `help_driver_fee`, `help_cancel_drive`, `help_no_show`, `help_reliability`. Same shape (`key`, `version`, `ar`, `en`); written from the app's rules and editable on the dashboard. |
| 2026-12-01 | 🗺️ **Trips riders need, papers being checked (M5 · H).** `GET /driver/trips-riders-need/{clusterKey}` adds `origin`, `destination`, `polyline`, pickup `lat`, `lng`, `addedMinutes` (in road order, each with its own `plannedLocal`), and `keep.seats`, `keep.seatPricePiastres`. `GET /driver/vehicles/{vehicle}` `papers[]` add `state: checking` (a renewal waiting for a person; `endsAt` keeps the approved date) and `renewalEndsAt`. `POST /commutes/{commute}/pause` answers `meta.undo` for a pause that starts on a later day (`null` from today). `seatsMax` is filled on every commute response. |
| 2026-11-30 | 🚗 **Driver ride day (M4).** `GET /driver/trips/{trip}/plan` adds `card`, `next.fromLabel` and `skipped[]`. `POST /trips/{trip}/location` marks the arrival at a pickup by GPS (150 m geofence); wait timers add `arrivalSource` (`gps` · `tap`), and a tap after a GPS arrival is a no-op. `GET /trips/{trip}` adds `endingEarly[]` and `stops[].doneAtLocal`. **New `GET /trips/{trip}/cash`**, and the cash summary adds `ratedStars`, `unpaidReported`, `canReportUnpaid`, `arrivedAtLocal`, `arrivalDeltaMinutes`. `/driver/home` `nextRun` adds `stops[]`, `nextRider` and `live` while the run is under way. |
| 2026-11-30 | 🚌 **Passenger ride day (M4).** `GET /bookings/{booking}` (her own) adds `phase`, `tripSessionId`, `live`, `pickupWalkMinutes` and `routePolyline`, from the same code as `nextJourney`. `live` adds `remainingMeters` (on board, along the stored road from the last GPS point) on both, and on board `progressPercent` is her share of her own ride along that road. iOS pushes with buttons carry `aps.category`. |
| 2026-11-30 | ✅ **Checklist lines (VAllDone).** `GET /driver/verification` `groups[]` and `GET /driver/home` `verification.groups[]` add `detail`: "until Mar 2029" on the driving licence, the plate (or make and model) on the car, `null` on ID and selfie. |
| 2026-11-30 | 🔎 **Find and ask (M2).** Seat requests add `bookingId` (her approved request's next ride). `alternatives` on a declined or expired request adds `earliestDepartureLocal` and `latestDepartureLocal`, and is now `null` instead of absent elsewhere. Search results and the trip page add `returnCount`. A seat offer's Home card `title`, its Activity `target` and the `offer.closed` event add `seatRequestId`. The guide's `GET /search/commutes` now documents `arriveBy` (`arrivalWindowStart`/`End` are only for older builds). |
| 2026-11-30 | 📱 **Vodafone Cash on iPhone (MPayVodafoneIos).** `GET /account/debt` `paymentMethods[]` add `instructionsIos` (localized, `null` except on `vodafone_cash`). |
| 2026-11-30 | 🪪 **Typed details optional, draft car, record and settings fields (M3, M6).** `PUT /driver/application/licence`: every field optional; the licence photo's `expiresAt` sets `licenceExpiry`. `missing` no longer lists `national_id`, `licence_number` or `licence_expiry`. `POST /driver/vehicles`: every field optional (a draft car with `{}`); the car-licence details and `car_photo_plate`'s new `plate` fill the draft car. `GET /commutes/{commute}/price` prices a draft with no car (`tier`, `approvedSeats` `null`). `GET /notifications/preferences` groups add `section {key, title}`. `GET /account/reliability` events add `minutesLate` and `stopLabel` (`DRIVER_LATE`) and `noticeHours` (cancels). `GET /account/record` `recent[]` adds `hoursBefore`, `ordinal`, `driverFirstName`, `reason`. **Breaking:** `ladder` is replaced by `ladders {lateCancel, missedPickup, lateBoarding}`. The commute `rules` section now shows its real shape. |
| 2026-11-30 | 💳 **Driver money fields (MOverdue, MShareHistory).** `GET /driver/drives` `fee` adds `weekSoFarPiastres`, `weekFrom`, `weekTo` and `overdue {owedPiastres, lateFeePiastres, dueAt, stopsDrivingAt}` (`null` when nothing is overdue); `soFarPiastres` is unchanged. `GET /account/debt/statements` `weeks[]` adds `firstDriveDate` and `lastDriveDate`. |
| 2026-11-30 | 🧩 **Fields for the mobile M1 screens.** `GET /home` and `GET /rides/overview` card `title` add `daysMask`, `direction`, `pickupEtaAt`, `alternativesCount`, `waitedMinutes`, `pausedFrom`; `nextJourney` adds `pausedFrom` and `alternativesCount`; `bookedThisWeek[]` adds `direction`. `GET /driver/home`: `verification` adds `groups[]` and `actionItem.side`; `upNext.details` adds `verification.groups` and `.trip`, `checking.trip`, `debt.ridersThisWeek` / `.daysMask` / `.lateFeePercent` / `.stopsAt`, and `roadDemand` (now with `demandCount`) on `drive_next` / `drive_today`; `nextRun` adds `card`, `cantCome[]` and `linkedCommute.completedAtLocal`; the request `rider` adds `verified`. `GET /driver/drives` rows add `commuteId`, `riderNames`, `finishedAtLocal`; request rows `addedMinutes`, `pickupLabel`; trips `arriveByLocal`, `leaveAtLocal`. Activity `target` adds `person`. |
| 2026-11-30 | 🧮 **The request card on Driver Home (D-01, D-13).** `pendingRequests.items[]` and `upNext.homeCard.request` are now full driver rows (`rider`, `fit`, `days`, `suggestedStop`, `impact`, day and commute fields), with the figures ready in the response. 🔴 When `impact` is `null`, `fit.arrivesOnTime`, `fit.lateMinutes`, `fit.projectedArrivalLocal` and, on `costs`, `fit.addedMinutes` are now `null` (before: on time and 0), on the request list and detail too. |
| 2026-11-30 | 📝 **Guide correction, no API change.** Sections 4.7, 4.16 and 8 still gave an older fee rule. Since D-03 the commission is taken out of the seat price: `max(round(rate × seat), minimum)`, and the driver keeps `seat − commission`. |
| 2026-11-30 | 💵 **What a seat is worth before a trip exists (D-03).** **1 new endpoint:** `GET /driver/onboarding-summary` → `{typicalSeatPiastres, keepPiastres}` for the saved Home → Work, or `null` (4.11). |
| 2026-11-30 | 🩹 **Fixes from the mobile M0 work: no more `{}` placeholders.** `GET /home` → `nextJourney` no longer carries empty objects or a `"0"` key, and now has **`card`**. Fields that don't apply are **absent**, as on the booking calls (also in `GET /driver/home` → `pendingRequests.items[]` and `upNext.homeCard.request`, and in the unused filters of recent searches). Her booking card now agrees everywhere: Home, the booking detail and Activity (live ride, pausing, deleted, open dispute); `upNext.homeCard.card.updatedAt` is filled for a booking. |
| 2026-12-02 | 🔀 **One support chat. Breaking for builds on `/support/conversation`.** The three `/support/conversation` calls are **removed**: use `GET /support/chat`, `POST /support/chat/messages` and `POST /support/chat/read` (4.20). The send takes `body`, `image` and `context`; messages add `hasImage` and `context`; the chat adds `expectedReplyMinutes`. New notification group `reminders` (on by default) holds `campaign_service`; `campaign_marketing` is in `news`. `support_reply` is in `messages`. |
| 2026-12-02 | ✍️ **He types his papers, a person checks them (D-08). Breaking.** The call that read a paper for him is **removed** and no renewal is approved without a reviewer. Both document uploads take `expiresAt`, and the car licence also takes `make`, `model`, `colour`, `seats` and `plate`; they replace the `declared*` fields. `seatsOnLicence` / `seatsOffered` stay on `GET /driver/verification`. The plate the reviewer approves becomes the plate riders see, and an approved ID ends on the date he typed unless the reviewer corrects it. |
| 2026-12-02 | 🏠 **A new draft starts from Home and Work (D-06).** `POST /commutes` now answers with `locations[]` filled from the driver's saved places: Home → Work going, Work → Home for `direction: return`. |
| 2026-12-02 | 📸 **Car photos are required (D-07). Breaking.** Submit, by button or by itself, needs `car_photo_front` · `car_photo_back` · `car_photo_inside` · `car_photo_plate`; `missing[]` names the ones still wanted. `completed` / `of` on `GET /driver/verification` and the Home verification summary now count the four items. |
| 2026-12-02 | 📍 **Backend brief, step 5: pickups where riders wait (D-04).** **1 new endpoint:** `GET /commutes/{commute}/road-pickups` (suggested and candidate pickups snapped to public places, riders counted, `tooFar` past the whole-trip cap). New settings `commute.demand_corridor_meters`, `commute.own_stops_max_added_minutes`, `commute.own_stops_max_added_meters`. |
| 2026-12-02 | 🪪 **Backend brief, step 5: verification in four items, why an item was refused, draft progress (D-06, D-07, D-09).** `GET /driver/verification` adds `groups[]` (`id_selfie`, `driving_licence`, `car_licence`, `car_photos` with four named slots), each with `state`, `parts[]`, `editable`, `rejection`, and `expectedHours`. Vehicle document types `car_photo_front` · `car_photo_back` · `car_photo_inside` · `car_photo_plate`. Each refused item carries `rejection {reason, reasonCode, side, canRetake, talkToUs}`. `GET /commutes` adds `stepsDone`/`stepsTotal` on drafts. `GET /account/debt` lists the payment method paid with last first (`paymentMethods[].lastUsed`). |
| 2026-12-02 | 🧭 **Backend brief, step 5: trips riders need, road demand, support chat (D-01, D-02, D-08, D-10, D-11, D-28, D-42 → D-46, A-10).** **5 new endpoints:** `GET /driver/trips-riders-need`, `GET /driver/trips-riders-need/{clusterKey}`, `POST /driver/trips-riders-need/{clusterKey}/draft`, `GET /commutes/{commute}/road-demand`, testing `POST /testing/demand/build-trips`. `GET /driver/home` adds `upNext.details`, `tripsRidersNeedCount`, `commission`, `isVerified`, `ridersNearYou`; `GET /driver/drives` fills `ridersNeedTrip` and adds `draft.missing[]`. New `422 DOCUMENT_EXPIRED`, also on a vehicle paper upload whose `expiresAt` has passed (was `VALIDATION_FAILED`). Activating a smaller car caps the trip's seats when no booked rider loses a seat. |
| 2026-12-02 | 🔁 **Backend brief, step 5: change car without dropping anyone (D-36, P-32).** **2 new endpoints:** `GET /driver/vehicles/{vehicle}/seat-plan` and `POST /bookings/{booking}/seat-move/decline`. `POST /driver/vehicles/{vehicle}/activate` takes `moves[]` and `keepOldCar[]`; a moved rider gets `seat_moved`; the old car can keep a weekday (per-weekday car schedule). |
| 2026-12-02 | 🚘 **Backend brief, step 5: driver profile, car papers, reliability (D-33, D-35, D-37, D-39).** **2 new endpoints:** `GET /driver/profile` (ETag) and `GET /driver/vehicles/{vehicle}` (`papers[]`). Paper reminders at 30 and 7 days (`daysLeft`); `paper_renewed` on an approved renewal. Reliability adds `counts`; 🔴 `events[].weight` is `full` · `light` (number in `points`); appeals take `reasonCode` and show `answerBy`. |
| 2026-12-02 | 👤 **Backend brief, step 5: profile (P-36 → P-38, P-43, Q-9). Breaking.** `GET /account/stats` is the profile screen in one payload (ETag). **6 new endpoints:** `GET /account/record`, `GET|POST|DELETE /account/photo`, `POST /account/phone/change` and `/verify` (`409 PHONE_TAKEN`). 🔴 `email` is gone from the account (Q-9); gender and date of birth are locked after sign-up (`422 FIELD_LOCKED`). A driver sees an approved passenger photo as `rider.photoUrl`. |
| 2026-12-02 | 🔔 **Backend brief, step 5: Activity and notification groups (A-07, A-08, P-35, P-42, D-41, BC-13). Breaking.** Inbox rows add `target {kind, id, card}` and `group`. 🔴 **Preferences are groups now**: `GET /notifications/preferences` → `sections[]` of groups; `PATCH` takes `groups[] {key, enabled}`; `422 NOTIFICATION_GROUP_LOCKED` replaces `NOTIFICATION_CATEGORY_LOCKED`; a switch governs the push, the inbox row is always written. Every request she sends writes an inbox-only `seat_request_sent`. New types `seat_moved`, `trip_live_for_you`, `way_back_live_for_you`, `trip_riders_need_near_you` (inbox only), `support_reply`, `paper_renewed`. |
| 2026-12-02 | 🧭 **Backend brief, step 5: Rides tab (P-33, P-34).** **New `GET /rides/overview`** (`next`, `requests`, `waitingLists`, `watching`, `bookedThisWeek`, `needsYouCount`; ETag/304). Bookings add `outcome`; the history list adds `rateBy` and `warning`. |
| 2026-12-02 | 📅 **Some dates on a seat request (Q-2).** `POST /commutes/{commute}/seat-requests` takes `dates[]` with `commitment: one_ride` (`422 TOO_MANY_DATES` over 5); one request, booked date by date on approval, full dates waitlisted. Seat requests carry `dates`. |
| 2026-12-02 | 🔎 **Backend brief, step 5: search (P-05 → P-08). Breaking.** 🔴 `dateFrom` / `dateTo` are gone: send `dates[]` (1–5 dates, `422 TOO_MANY_DATES`). Result cards add `fit`, `instantBook`, `isNewDriver`, `walkMinutes`, `walkIsEstimate`; `meta.nearestAlternative` on an empty search. **New `GET /search/commutes/preview`** (`route`, `count`). Demands: `POST` is idempotent (`200` with the existing one; `409 DEMAND_EXISTS` is no longer sent), `state`, `endedAt`, and `flipFromSeatRequestId` / `flipFromBookingId` to watch the way back; `match_found` carries `criteria`. |
| 2026-12-02 | 🏠 **Backend brief, step 5: Home in one bounded call, places (BC-14, P-02 → P-04, P-09).** 🔴 **`GET /home` drops** `verification`, `demandAlert`, `topMatches` and `savedSearches`, and **adds** `watching {count, items[]}` and `recentSearches[]` (P-03). 🔴 **`GET /driver/home` drops** `laterThisWeek` (see `GET /driver/drives/week`) and `stats.avgDetourMinutes`, and **adds** `badges`. Each runs at most 12 queries; the trip page at most 8, with a 60 s per-trip cache. **`GET /me/recent-searches`** is one row per route with `matchCount`, `routeMatchCount`, `demandId`, `daysMask`, `arriveByLocal`, `leaveAtLocal`, `direction`. **6 new endpoints:** `GET /places/popular`, `GET|POST|PATCH|DELETE /me/places` (`409 PLACE_KIND_TAKEN`), staging `POST /testing/places/build-popular`. The leave-now walk starts at her saved Home (going) or Work (way back). |
| 2026-12-02 | 📍 **Starter places on a new rider's Home.** `GET /places/popular` falls back to up to 4 admin-kept starter places (`placeId: null`, `rideCount: null`) when nothing is popular near her, so Home is never empty. Admin: Configuration → Starter places. |
| 2026-11-30 | 🧩 **Step 4 follow-ups.** A drive whose scheduled time has passed but whose declared running-late time is still ahead counts as the next drive of a delete and as a drive of a pause from that day (priced from its scheduled time). Owed rides move off a booking a pause, delete or swap frees. The push `removed_from_commute` is gone (its only sender, the driver's remove-from-all-days, was removed in BC-17). One `card.updated` version per rider per Action. |
| 2026-11-30 | 💱 **Backend brief, step 4: re-pricing on the commission start date (BC-15).** No new endpoint. 🔴 **When staff change the commission rate or minimum on the dashboard, every future drive is re-priced with the new split** (`GET /commutes/{commute}/price`, `keepPiastres` / `feePiastres` and the plan follow); **a rider already booked keeps her seat price**, only the YuGo fee and what the driver keeps on her seat move. A nightly sweep (`pricing:reprice-future-trips`) catches any drive missed. |
| 2026-11-30 | 🚗 **Backend brief, step 4: the Drives tab (D-28).** **3 new endpoints:** `GET /driver/drives` (requests, today, draft, trips, week, fee, ridersNeedTrip; at most 3 rows per section with `total`; ETag/304) and the See all lists `GET /driver/drives/today` and `GET /driver/drives/week?from=` (4.11). |
| 2026-11-30 | 💵 **Backend brief, step 4: earnings (D-32).** **1 new endpoint:** `GET /driver/earnings?month=YYYY-MM` → `keptPiastres`, `rides`, `weeks[]` and cursor-paged `pastDrives` (4.16); no fee anywhere in it. |
| 2026-11-30 | 🧾 **Backend brief, step 4: the passenger's payments (P-40).** The passenger side of `GET /account/debt` gains `owedOn`, `thisMonth[]` (rides, fees and unpaid rides with `paid_cash` · `added_to_next` · `disputable` · `on_hold` · `dropped`) and `limits` (`maxDays`, `maxPiastres` from settings); `owedNowPiastres` includes unpaid rides owed to a driver. |
| 2026-11-30 | 🔁 **Backend brief, step 4: changing plans (P-30, P-31, D-29's change part, BC-3). Breaking.** A change proposal now covers the whole trip (both directions) and **starts on its date**: `effectiveFrom` ≥ 7 days (`422 CHANGE_TOO_SOON`), with `daysMask`, `arriveByLocal` (going), `leaveAtLocal` (way back), `pickupPoints`, `note`. Each affected rider answers **`keep` · `leave`** by her own `answerBy` (8 PM on her last ride before the change); silence is `leave`. On the date it applies to everyone, leavers' seats are freed with no fee or record (`time_change_left`), dropped weekdays are cancelled (`schedule_changed`), and the **waiting list is kept**. 🔴 **Removed:** the revise call (`PATCH` on a driver proposal), `version`, `scope`, `scheduledTripId`, `tripId`/`tripDate`, `expiresAt`, `passengers[]`, `myResponse`, `bookingId` on proposals, answers `accepted` · `rejected` · `withdrawn`, statuses `REJECTED` · `EXPIRED`, seat-request status `TERMS_CHANGED`, pushes `change_proposal_received` · `_revised` · `_applied` · `_rejected` and `waitlist_cleared_by_change`, the testing `…/expire` call on proposals. **New:** `GET /driver/commutes/{commute}/change-proposals/preview`, `riders[]` on the driver's list, the rider's `answerBy`, `myPickup`, `lastRideIfLeaving`, arrival/leave times; pushes `time_change_received` (Keep riding · Leave for free), `time_change_reminder`, `time_change_left`, `time_change_applied`, `time_change_answered`, `waitlist_terms_changed`; testing `/testing/change-proposals/{proposal}/deadline` and `/effective`, job `proposals`. **Leaving a group (P-30):** `GET /groups/{group}/leave-preview`, `POST /groups/{group}/leave {lastRideDate, reasonCode}` (`422 LAST_RIDE_DATE_INVALID`); the group notice period and `noticePeriodDays` are gone. |
| 2026-11-30 | 🗓️ **Backend brief, step 4 (changing plans), the Manage sheet. Breaking.** **New:** `GET /commutes/{commute}/upcoming-days`, `GET /commutes/{commute}/days/{date}/cancel-preview` and `POST /commutes/{commute}/days/{date}/cancel` (a day per leg, with Undo), `GET /commutes/{commute}/pause-preview`, `GET /commutes/{commute}/delete-preview`, staging `POST /testing/commutes/{commute}/pause/apply-now` (4.5, 4.17). 🔴 **Pause takes `{ from }`**: new requests close at once, the fee is charged at the tap by notice on the first day off, drives go on until `from`, riders are not put on a waiting list, and resume after `from` offers them their weekdays back first; resume before it cancels the pause and refunds the fee. 🔴 **Delete** archives both directions with Undo; the fee is on the next drive only (free at 24 h, 10 %, 25 % under 10 h); `409 COMMUTE_LIVE` replaces `COMMUTE_TRIP_IN_PROGRESS` on delete. New errors `409 COMMUTE_NOT_PAUSABLE`, `409 COMMUTE_LIVE`, `409 CAR_CHANGE_DROPS_RIDERS`. New pushes `commute_pausing`, `commute_pause_cancelled`, `commute_resumed_seat_back`, `vehicle_changing`; `vehicle_replaced_seat_cancelled` is no longer sent, and `commute_paused_seat_cancelled` only when a trip is stopped (a lapsed paper, a suspension, unpaid fee, staff), not for the driver's own pause. 🔴 **Activating another car keeps every booking** (BC-7). The booking detail adds `card`, `displacementReason`, `pausedFrom`, `lastRideBeforePause`, `stillYours`, `alternatives` (P-32); `GET /driver/home` adds `pause` (H15). **Removed (BC-17):** the commute cancel preview with `?action=`, the per-trip "Cancel today" preview and cancel, the driver's one-rider cancel and its preview (`PATCH /bookings/{booking}/cancel` is the passenger's only), the car replace preview and the two staging pause calls. |
| 2026-11-30 | 💸 **Backend brief, step 4: the YuGo fee (D-30, payment methods). Breaking.** `GET /account/debt` drops `instapay` and gains `reference` (her stable payment reference) and **`paymentMethods[]`** (set by staff on the dashboard, in order; InstaPay links only on `ipn.eg`; Vodafone Cash `ussd` filled with what she owes). Each side gains `owedNowPiastres`, `lastPayment`; the driver side `projectedByFridayPiastres`, `rate`, `commissionPercent`, `commissionMinPiastres`, `week.drives[]`, `stopsDrivingAt`. 🔴 `POST /account/debt/payments` takes **`paymentMethodId`** and a required **`receiptImage`**; `instapayReference` is now the optional `reference`. Payments gain `part_paid`, `reasonCode`, `receivedPiastres`, `stillOwedPiastres`, `owedPiastres`; `debt_payment_rejected` carries them. `GET /account/debt/statements` adds `weeks[]` (8 weeks of history with `open` · `part_paid` · `paid`). Overdue now closes new requests (`intake: PAUSED_FOR_FEE`) from the first Friday. Testing reject takes `reasonCode` and `receivedPiastres`. |
| 2026-11-29 | 🚗 **Backend brief, step 3 (ride day and cash). Breaking.** 🔴 **The group attendance calls (`/groups/{group}/attendance`) are removed** (BC-17): the evening answer is **`POST /bookings/{booking}/attendance`** `{answer: "coming"}` and **`POST /bookings/{booking}/skip`** (P-22), and `nextJourney.checkIn` is `{answer, canAnswer, freeUntil, freeUntilLocal}`; `attendance` counts are over the day's riders (the driver is not counted); `GROUP_ATTENDANCE_NOT_DECLARABLE` is gone. 🔒 **The plate is sent only from 00:00 Cairo on the ride's date** (BC-16), with `vehicle.plateShownFrom`. Pushes `evening_check` (21:00), `drive_tomorrow` (22:00), `leave_now`, `leave_now_driver` (replaces the driver's `trip_starts_soon`), `driver_running_late`, `rider_cant_come_today`, `unpaid_reported`, `unpaid_dispute_decided`. Home: `driverStartLocal`, `pickup.walkMinutes`, `live.comingFromLabel` (P-21, P-24). Booking: `attendanceAnswer`, `owedRidesPiastres`, `amountToPayPiastres`, `cashStatus`, `runningLate`, `arrivedAt`/`arrivedAtLocal`/`arrivalDeltaMinutes`, `keepRiding` (P-24, P-26, P-27). Cancel preview: `freeUntil`, `percent`, `next`, and `reason: driver_running_late` (P-27, P-28). No-show: `driverArrivedAt(Local)`, `waitedMinutes`, `ordinal`; the dispute `reason` is now a code (`i_was_at_pickup` · `driver_not_at_point` · `something_else`) with `note` (P-29). New `GET /bookings/{booking}/end-early-preview` (P-25), `GET /driver/trips/{trip}/plan` (D-21), `GET /trips/{trip}/running-late-preview` and `POST /trips/{trip}/running-late` (D-23, `422 RUNNING_LATE_CAP`, `409 RUNNING_LATE_TOO_LATE`), `POST /trips/{trip}/wait-timers/{booking}/extend` (D-22, `409 WAIT_ALREADY_EXTENDED`), `GET /trips/{trip}` adds `stops`, `nextStop`, `graceEndsAt(Local)`, `POST /trips/{trip}/cash` and `POST /bookings/{booking}/unpaid-report` (D-27, `409 UNPAID_REPORT_NOT_ALLOWED`); the passenger's "I paid" is the existing debt-entry appeal (P-41). End drive leaves a rider on board open; GPS drops riders off (D-25). Live Activity `POST`/`DELETE /bookings/{booking}/live-activity` and `/trips/{trip}/live-activity` (A-05). Quick replies `GET /chat/quick-replies` and `quickReplyKey` on messages (A-06). Testing: `/testing/attendance/evening-check/run`, `/testing/trips/{trip}/leave-reminders/run`, `/testing/clock/plate-day`, `/testing/debt/entries/{entry}/appeal/decide`. |
| 2026-11-29 | 🙋 **Backend brief, step 2 (setup and asking). Breaking.** D-03 the fee comes out of the seat price (`keepPiastres`, `feePiastres`). D-05 one setup creates both directions; the separate way-back call is gone; publishing waits for verification (`AWAITING_VERIFICATION`). D-31 ride rules. 🔴 **Every request has `answerBy`** (P-14, `422 REQUEST_TOO_LATE`, `EXPIRED`, `seat_request_expired`; `expiresAt` is gone). Both ways in one request (`withReturn`, `requestGroupId`, `returnLeg`, `/driver/seat-request-groups/{group}/approve|reject`, `409 SEAT_REQUEST_GROUPED`, `422 RETURN_NOT_LINKED`). `POST /seat-requests/{seatRequest}/seen`. Decline needs `reasonCode`. Suggest a pickup with `allowKeep`, Undo and `POST .../counteroffer/keep` (`409 KEEP_NOT_ALLOWED`); `seat_counteroffer_answered` replaces the accepted/declined pushes; `seat_counteroffered` is `pickup_suggested`. Accept has Undo and `firstRide`. Driver card `fit`, `rider`, `days`, `suggestedStop`, `?sort=best`, `meta.counts`, `meta.autoBookSuggestion`; `PATCH /commutes/{commute}/auto-book` and `rider_auto_booked`. Trip page (P-09) `driver.fullName`, `rules` as chips, `days`, `instantBook`, `linkedReturn`, `pickup`, `reviews`, `price`. `returnOptions` (P-11), pickup preview `driverStops` (P-13), Home `stack` (P-20). Testing: `POST /testing/seat-requests/{seatRequest}/expire-now`. |
| 2026-11-29 | 🪑 **Waiting list by day, seat offers and swaps (P-19, D-18, BC-6). Breaking.** The waiting list is kept **per weekday** (a rider can wait on Tuesdays only) and has **no position**: `waitlistPosition` is removed everywhere; the seat-request shape gains **`waitingWeekdays`**. New **`DELETE /seat-requests/{seatRequest}/waitlist/{weekday}`** leaves one weekday's list; her booked days are untouched. **Seat offers (P-19):** a freed seat goes to everyone waiting on that weekday at once, first to take it wins; new offer fields `scope` (`one_date` · `every_weekday`), `weekday`, `fromDate`, `firstToTake`, `headStartUntil` and the A-01 `card`; `offerGroupId` is set on every offer and the group accept/decline work for weekly offers too. Taking a weekly offer books every future date of that weekday. A swap's chosen rider gets a head start, widened by the new `swaps:widen-offers` sweep (every minute) or `POST /testing/seat-offers/{offer}/widen-now`. **Driver waiting list (D-18):** new `GET /driver/commutes/{commute}/waitlist/by-day` (booked and waiting riders per weekday, in join order, with `offer.firstToTake`) and `DELETE /driver/waitlist/{seatRequest}` (push `removed_from_waitlist`, Undo). Removed (BC-17): the driver's all-commutes waiting list, the per-commute waiting list and the manual offers to chosen riders (`/driver/waitlist`, `/driver/commutes/{commute}/waitlist`, `/driver/commutes/{commute}/waitlist/offers`). `DELETE /driver/seat-offers/{offer}` on a swap head start offers the seat to everyone. **Swaps (D-18, BC-6):** new `GET /driver/commutes/{commute}/swaps/preview` and `POST /driver/commutes/{commute}/swaps` (`scope` `every_weekday` · `one_date`, `reason` required and never returned; ≥ 16 h before the first ride it touches, else `409 SWAP_TOO_LATE` with `hoursAway` and `nextPossibleDate`; `409 SWAP_RIDER_NOT_BOOKED`; no fee or record for anybody; Undo). It applies 16 h before through the new `swaps:apply-due` sweep (or `POST /testing/swaps/{swap}/age`): her bookings become **`REMOVED_BY_SWAP`** (`cancelCode` `swapped_out`), and the chosen rider gets the seat first. Removed: the replacement offer on a booking (`/driver/bookings/{booking}/replacement-offer`), the booking's `replacementOffer`, offer `source: replacement`, `closedReason: replaced_booking_cancelled`, cancel code `replaced`, the pushes `seat_replacement_accepted` / `seat_replacement_declined` and the `REPLACEMENT_*` errors. |
| 2026-11-29 | ⭐ **Ratings show first names, both ways, with tag counts (A-09, BC-8).** Review items on `GET /commutes/{commute}/reviews`, `GET /ratings/about-me` and a public profile gain `reviewerFirstName`, `createdAt`, `relativeDate` (`this_week` · `last_week` · `YYYY-MM`, Cairo) and `canReport`; 🛑 `month` is removed. Both lists add `meta.summary { average, count, tags: [{ key, label, count }] }`. `GET /ratings/about-me` takes `?subject=driver\|passenger`. **1 new endpoint:** `GET /ratings/tags?subject=driver\|passenger`. 🛑 Tags are now `on_time` · `safe_driving` · `clean_car` · `friendly` · `quiet` about a driver and `on_time` · `ready_at_pickup` · `friendly` · `quiet` about a passenger; `great_company`, `comfortable` and `would_ride_again` are gone and a tag for the other side answers `422`. New push `rating_received` to the driver when a rating about him is revealed. The Terms and Privacy texts say reviews show the reviewer's first name and when it was written. |
| 2026-11-28 | 🧱 **Backend brief, step 1 (foundations). Breaking.** 🔴 **BC-9:** `commitment` is `one_ride` · `every_week` everywhere (was `trial` · `recurring`); the group member `role` is `driver` · `every_week` · `one_ride` (was `member` · `trial`); `nextJourney.isTrial` is now `isOneRide`. 🔴 **BC-11:** a trip's `status` is `DRAFT` · `AWAITING_VERIFICATION` · `ACTIVE` · `ARCHIVED` (no `PUBLISHED`, no `PAUSED`), with new `intake` (`OPEN` · `PAUSED_FOR_FEE` · `PAUSED_FOR_PAUSE`), `operation` (`RUNNING` · `PAUSED` · `STOPPED`), `operationReason` and `pausedFrom`; `pausedReason` is gone (`commission_unpaid` is now `debt_unpaid`); driver request and waiting-list rows carry `commuteStatus`, `commuteIntake`, `commuteOperation`, `commuteOperationReason` (no `commutePausedReason`); new `409 COMMUTE_NOT_TAKING_REQUESTS`. **New:** the `card` object (1.15) and `upNext` + `needsYouCount` on `GET /home` and `GET /driver/home`; `ETag`/`304` on both (1.14); `Idempotency-Key` on push actions with `422 IDEMPOTENCY_KEY_REUSED` (1.12); Undo with `meta.undo` on a driver's decline, **`POST /undo/{token}`** and `410 UNDO_EXPIRED` (1.13); realtime `card.updated` on `private-user.{userId}` (6.2); staging `POST /testing/undo/{token}/expire`. Inbox rows and pushes now go out through the outbox: written within a second or two after the change commits, never for a change that rolled back. |
| 2026-11-28 | 📣 **Campaigns, no new endpoint.** Two new notification types from the dashboard's Campaigns page: **`campaign_service`** (the new `reminders` group, on by default) and **`campaign_marketing`** (the `news` group, off by default). Title and body are written by staff and already in her language; push unless the campaign is inbox-only; `data.campaignId` and optional `data.link` (the same screen list as `announcement`). Show them with the generic inbox card. |
| 2026-11-28 | 💬 **Support chat** (4.20). New **`GET /support/chat`**, **`POST /support/chat/messages`**, **`POST /support/chat/read`**: the member writes to YuGo support, staff answer from the dashboard; open to suspended and banned members too. Replies arrive live as **`support.message`** on `private-user.{userId}` and as the new **`support_reply`** notification (safety, push and inbox). Outside support hours a `system` auto-reply says when someone will answer. `GET /support/contact` → `chat` is no longer `null`: it carries the hours (`open`, `opensAt`, `closesAt`, `nextOpenAt`). |
| 2026-11-28 | 📲 **App version and update prompts.** New public **`GET /app/version?platform=&version=`** (4.19): latest and minimum version per store, the store link, `forceUpdate`, what's new, and for this install `updateRequired` (block) / `updateAvailable` (suggest). New optional headers **`X-App-Platform`** and **`X-App-Version`** (1.4.1): send them on every request and a version that must update gets **`426 APP_UPDATE_REQUIRED`** everywhere except `GET /app/version`; without them nothing changes. New notification type **`app_update`** (4.14), push and inbox, once per version, only to members on an older version. The product is now called **YuGo / يوجو** in every text the server writes. |
| 2026-11-26 | 📍 **Google Maps cost, Asks 2 and 3.** New **`GET /places/suggestions`** (4.6): YuGo's own points near her or by name, learned from published commutes, demands, seat requests and pickup changes; a private pin is shown only once 3 people picked within 50 m; Google coordinates kept 30 days (`places:refresh-coordinates`, daily 02:45 Cairo). Call Google only when it returns nothing. **Live trip:** `points[].heading` on `POST /trips/{trip}/location`, `heading` in `position` and in `location.updated`; new **`trip.pickup_eta`** on `private-user.{userId}` with `pickupEtaAt` and `stopsBeforeYou`. Search no longer reverse-geocodes her start and end on the server (only saved points are checked). |
| 2026-11-26 | 🗺️ **The server sends the road again** (Google Maps cost, Ask 1). `polyline` is a Google encoded polyline on `GET /commutes/{commute}/route-preview`, `routePolyline` on the driver's commute, `route.polyline` on `GET /commutes/{commute}/public` and `counteroffer-options`, `polyline` on `navigation-route` (the day's road) and `driver/seat-requests/{id}/route-preview` (with her points), and new `polyline` on `pickup-preview` / `dropoff-preview` (start → her points → end). Draw it and skip your own Routes call; it is `null` when the server has no road younger than 30 days or Google did not answer, and then the app asks Google as before. Roads are fetched again every 7 days (`commutes:refresh-roads`, daily 02:30 Cairo); distance, duration and price stay as published. Search results and match cards still carry no road. |
| 2026-11-24 | 🔁 **Return trips, round 3.** Return proposals add `changes` / `previous` `estimatedArrivalTime` (the route's end for the driver, her drop-off for her). The passenger's proposals add `myPickup`. The driver's `upcomingTrips[]` add `timeLocked` / `timeLockedAt`. The trip session adds `expectedArrivalAt`, the arrival the still-driving check counts from. |
| 2026-11-24 | 🔁 **Return trips, round 2.** `commute.returnCommute` adds `seatPricePiastres` and `seatsAvailable`, and comes on a waiting-list application too. Driver day rows (`GET /driver/trips`, `nextRun`, `laterThisWeek[]`, his `upcomingTrips[]`) add `linkedCommute`. The driver's booking rows add `linkedBooking`. `route-preview` adds `alsoOnLinked`. `nextJourney.dropoff` adds `estimatedArrivalAt` / `estimatedArrivalLocal`. Change proposals add `direction`. |
| 2026-11-23 | 🔁 **Return trips (items 38, 39, 40, 46).** `direction` is `going` · `return` (old `to_work` / `to_home` are read as aliases). A Return is timed by `promisedDepartureTime` and never re-timed; its arrival is estimated. New day fields `direction`, `promisedDepartureAt` / `Local`, `estimatedArrivalAt` / `Local`. `POST .../return` makes a **linked** Return with the same days and seats and no times; `returnOfCommuteId`, `goingCommute`, `returnCommute`; deleting either side clears the link. **`COMMUTE_OVERLAPS` is replaced by `409 COMMUTE_SCHEDULE_OVERLAP`** (10-minute gap, also on draft schedule save, resume and change proposals). New `422 COMMUTE_NOT_GOING`, `409 COMMUTE_RETURN_EXISTS`. Search and demands take `direction` and `leaveAt` (window `returnWindowMinutes`, 30); `returnDemand` saves the ride back in one call. Seat requests carry `commute.returnCommute`; driver rows carry `alsoOnLinked`. Notifications carry `data.direction`. `GET /commutes/options` drops `defaults.direction` and adds `returnWindowMinutes`, `commuteGapMinutes`. New `POST /testing/commutes/linked-pair`. |
| 2026-11-20 | 🔧 **`GET /testing/push-log` no longer answers `500`** when a stored push token can't be decrypted or the push provider can't start. It gains `pushProviderError` and `devices[].pushTokenReadable`. Push rows can fail with `token_unreadable` (the token is cleared) or `push_provider_error: …` instead of the job crashing. `meta.pushTokens` on `POST /testing/notifications` counts the tokens before sending (4.17). |
| 2026-11-20 | 🧪 **Patrol run requests of 2026-11-20.** 🔴 A stop more than **3 km** from the road is refused with `422 COMMUTE_ROUTE_INVALID`: on a draft (`PUT /commutes/{commute}/route`, `pickups.{index}` / `dropoffs.{index}`, measured from the road between origin and destination) and on a change proposal or a change applied at once (`pickups.{index}`, measured from the commute's current route). Switching car compares the seats each day offers: the commute's default counts only when some day has no seats of its own. Seat offers gain **`conflictingSeatRequestId`**. `nextJourney` gains **`tripSessionId`**; `GET /safety/live-shares` takes `?tripId=`. `GET /driver/eligibility` documented as it is sent: `blockers[]` are objects. Testing (4.17): `/testing/seat-requests/{seatRequest}/close` takes `EXPIRED` and `ENDED`; new `PATCH /testing/account/fields`, `POST`/`/testing/commutes/{commute}/pause` (removed 2026-11-29), `GET /testing/push-log`; `POST /testing/notifications` answers `meta` with the push facts. |
| 2026-11-19 | 🧪 **Patrol run requests of 2026-11-19.** `nextJourney.live` is filled from the same itinerary as `GET /trips/{trip}/location`, and `driverDelay: "passed_your_stop"` also comes from the car's GPS (300 m past her stop along the route). New **`graceStartsAt` / `graceEndsAt`** on `nextJourney.live` and `GET /trips/{trip}/location`. Seat requests gain **`endedAt`** and `updatedAt`. A `REJECTED` change proposal no longer blocks a new one. `lastSearchedAt` matches on the saved filters only. 🔴 A driver's "offer to all" now gives each member **one offer per morning** in one `offerGroupId`, and accepting the group books every morning still open. Member-facing texts say YuGo. New and changed testing calls in 4.17. *Later the same day (D-0049):* pickup-change rows gain `expiresAt` / `expiredAt` and the status **`EXPIRED`** (notifications `pickup_change_expired`, `pickup_change_expired_for_driver`; testing call `POST /testing/pickup-requests/{pickupRequest}/expire`). A day cancelled by staff gives each passenger `trip_day_cancelled_by_platform` and `cancelledReason: "cancelled_by_platform"`. |
| 2026-11-19 | 🧪 **More testing calls for Patrol (staging only, 4.17).** An expire call for change proposals (replaced on 2026-11-30 by `/deadline` and `/effective`), `POST /testing/seat-requests/{seatRequest}/close`, `POST /testing/trips/{trip}/cancel-by-platform`, `POST /testing/driver/application/state`, `POST`/`DELETE /testing/driver/blocker`. A change proposal past its `expiresAt` now turns `EXPIRED` within a minute. New eligibility blocker `not_eligible` (testing only). |
| 2026-11-17 | ⏸️ **Staff can pause a commute (C04). No new endpoint, no field changed or removed.** New `pausedReason` value **`by_staff`** and a new commute field **`pausedMessage`** (staff's text for the driver; `null` otherwise). Upcoming confirmed seats are cancelled with no fee, as with the other automatic reasons. Only staff resume it: the driver's Resume and Publish answer the existing `409 COMMUTE_INVALID_TRANSITION`, with `fields.pausedReason: ["by_staff"]`. The driver also gets a `staff_message` in the inbox. `pausedCommuteReasons` on `GET /driver/home` can carry `by_staff` (and `gender_review`). Staff warnings to a member (D20) arrive as an ordinary `staff_message` titled "A warning from RAFEEQ". |
| 2026-11-16 | 💬 **Rating prompt and inbox text.** Every notification `body` now reads on its own without the `title`, in English and Arabic, and names the driver, passenger or day where it matters (38 types reworded; `seat_offered` and `seats_offered_by_driver` now carry the driver's name, `rating_reminder` the trip's day). Stated: a booked next commute never holds `ratingPrompt` back; `POST /testing/reset` clears the rating-prompt history; `POST /testing/bookings/{booking}/age` moves the weekly rule's "last rating". Testing: **`GET /testing/rating-prompt`** says why each recent booking is or isn't prompted. |
| 2026-11-16 | 🎨 **Designer follow-ups of 2026-11-16.** `ratingPrompt` on `GET /home` gains `pickupLocal`, `pickupLabel` and `unusualKind` (`dispute` · `report` · `late` · `ended_early`). `GET /my-bookings` takes `groupId` and `includeCancelled=1` (with `scope=upcoming`). `sharedWithName` on live shares. `account.banned` frame shape stated (6.3). New **`409 BOOKING_NOT_RATEABLE`**. Testing: **`POST /testing/bookings/{booking}/rating-prompt`**, **`POST /testing/realtime/account-banned`**. |
| 2026-11-21 | 🧭 **Owner decisions of 2026-11-21.** `GET /content/{key}` is **public**, with new keys `privacy`, `help_verification`, `help_contributions`, `help_cancellations`. Bookings carry `departureAt` / `departureLocal`; `pickup_time_changed` pushes only when her pickup moves by more than 5 minutes; from 12 h before departure a new rider that would move a pickup by more than 5 minutes answers `409 BOOKING_MOVES_FROZEN_PICKUP`, and `blockReason` on a request's route impact is `promised_arrival` or `frozen_pickup`. New `canceledTrip` on `GET /home`. Chat stays open 1 hour after the ride. `GET /matches?demandId=`. The trusted-contact SMS goes only to the contact picked for auto-share; `01000000000` never receives an SMS. Details: `FLUTTER_BACKEND_REQUESTS_2026_11_21_ANSWERS.md` (removed 2026-12-02, in git history). |
| 2026-11-16 | 🧭 **Owner decisions of 2026-11-16.** 🔴 **A banned member finishes the ride under way**: until it ends, Home, the trip, its location, check-in / no-show / drop-off / complete, wait timers, the booking and its chat keep answering; `suspension.activeTripId` on `GET /auth/me`, `GET /home` and `GET /driver/home` (new `suspension` key on both Homes), and `error.fields.activeTripId` on a refusal while riding. Reverb **`account.banned`** on `user.{id}`. New **`ratingPrompt`** on `GET /home` (`first_ride` / `weekly` / `unusual`) and **`POST /bookings/{booking}/rating-prompt/dismiss`**. A disputed no-show fee is left out of her next fee line while the dispute is open: `noShow.feePiastres`, `noShow.dispute.feeOnHold`. 🔴 **`PATCH /seat-requests/{seatRequest}` on `WAITLISTED` sends it back to the driver** as a pending `waitlist_application` (also takes `requestedDaysMask`); `waitlistPosition` is always `null` to the passenger; no waiting-list cap by default. `summary {carried, noShows, outcome}` on a completed trip session. Trusted contacts: one SMS when added; auto-share goes to **one** chosen contact (`autoShareTrips`, `meta.autoShareContactId`, `PUT /safety/auto-share {contactId?}`), and switching it on mid-run sends at once. InstaPay handle and name can't be saved empty. New **`GET /support/contact`**. `GET /content/{key}` is `404` while both languages are empty. Testing: **`GET /testing/safety/contact-messages`**. |
| 2026-11-16 | 🧪 **Patrol findings of 2026-11-15.** 🔴 **Search keeps full commutes**, with `isFull` on the card and on `otherDays[]`, so a passenger can reach a full commute's waiting list (BOOK-18). `GET /groups/{group}/attendance?tripId=` lists every seated member, `NO_RESPONSE` for those who have not answered. 🔴 **A banned account gets `403 ACCOUNT_SUSPENDED` on `GET /home` and `GET /driver/home` too**, and the refusal carries `permanent`. `POST /trips/{trip}/complete` closes a run from `EN_ROUTE` / `AT_PICKUP` when every passenger is a no-show or already dropped off. `PATCH /seat-requests/{seatRequest}` works on `WAITLISTED` and keeps her position. `instapay` falls back to env values, and to a test payee on staging. Testing: `POST /testing/driver/approve` takes `{approvedSeats?, tier?, hasAc?}` and keeps an approved car's values; `POST /testing/reset` restores a cast account's name. |
| 2026-11-15 | 🧪 **Testing calls for Patrol (staging only, 4.17).** New `POST/GET/DELETE /testing/faults` and `POST /testing/rate-limit` (slow or failing answers for the caller's own token), `POST /testing/otp/expire` and `/otp/unlock` (no token, test numbers only), `POST /testing/session/revoke`, `POST /testing/reset`, `POST /testing/seed/past-bookings`, `POST /testing/seat-requests/{seatRequest}/age`, `POST /testing/debt/seed`, `POST /testing/credits`, `POST /testing/bookings/{booking}/fields`, `PUT/DELETE /testing/content/{key}`, `POST /testing/trips/{trip}/location/age`, `POST /testing/push`. New codes `TEST_NUMBER_ONLY`, `OTP_NOT_REQUESTED`, `FAULT_LIMIT_REACHED`, `TRIP_IN_PROGRESS`, `REQUEST_STILL_PENDING`, `BOOKING_NOT_CANCELLED`, `DRIVER_NOT_APPROVED`. |
| 2026-11-15 | 📲 **Auto-share live trip (SAFE-14).** New **`PUT /safety/auto-share`** `{enabled}` → `{enabled, available}`, one switch per account. `GET /safety/emergency-contacts` adds **`meta.autoShare`** and **`meta.autoShareAvailable`**. When it is on, each trusted contact gets an SMS with a live link as her trip leaves; the shares carry **`source: "AUTO"`** in `GET /safety/live-shares` (manual ones `MANUAL`). New inbox and push types **`live_trip_auto_shared`** and **`live_trip_auto_share_failed`**. Removing a contact ends that contact's links. `autoShareTrips` on a contact is ignored. New staging-only **`GET /testing/safety/auto-share/messages`** (4.17). |
| 2026-11-15 | 🛡️ **Safety leftovers.** The home journey (`GET /home`, `nextJourney`) carries **`noShow`**, the same object as on the booking (4.11). `GET /safety/emergency-contacts` answers **`meta: {limit, canAdd}`** (4.12). A bad phone number on a trusted contact now answers **`422 VALIDATION_FAILED`** with `error.fields.phone` (it answered `500`); her own number is refused with **`422 EMERGENCY_CONTACT_SELF`**. New staging-only **`POST /testing/account/suspension/appeal/decide`**, **`POST /testing/account/suspension/age`** and **`POST /testing/account/ban`** (4.17); `POST /testing/driver/suspend` with `scope: "account"` is documented as working for any account. 4.2 now lists what stays open for a permanent ban. |
| 2026-11-15 | ⚖️ **No-show dispute, report case numbers, push taps.** Her booking carries **`noShow`** `{confirmedAt, disputableUntil, dispute {status, reason, disputedAt, resolution, resolvedAt, note}}` on `GET /bookings/{booking}` and `GET /my-bookings` (4.7). **`POST /bookings/{booking}/dispute` now answers `201` with the booking** (it answered the attendance row), and its refusals have one code each: `409 ATTENDANCE_NOT_DISPUTABLE` (was `ATTENDANCE_NOT_CONFIRMABLE`), `409 ATTENDANCE_ALREADY_DISPUTED` (was `ATTENDANCE_NOT_CONFIRMABLE` with `fields.dispute`), `422 ATTENDANCE_DISPUTE_WINDOW_CLOSED` (unchanged); a booking with no attendance row is now `409 ATTENDANCE_NOT_DISPUTABLE`, not `404`. Staff decide no-show disputes on the dashboard; the passenger gets **`no_show_dispute_decided`** (`bookingId`, `tripId`, `resolution`). Reports carry **`caseNumber`** (`RP-` + six digits). Every push now carries **`notificationId`**, the inbox row's id; its other keys already matched the row. New staging-only **`POST /testing/bookings/{booking}/dispute/decide`**, **`POST /testing/incidents/{incident}/decide`** and **`POST /testing/incidents/{incident}/age`** (4.17). |
| 2026-11-15 | 🧾 **History order.** `GET /my-bookings?scope=past` now sorts a cancelled seat by `cancelledAt` and every other seat by its trip's departure, newest first. Seats cancelled today for later dates no longer push today's finished ride off the first page. Same fields, same `meta` paging. |
| 2026-11-15 | 🧪 **New staging-only `POST /testing/commute-demands/{demand}/expire`** (4.17): an active saved ride request becomes `EXPIRED` now, as the nightly job leaves it. **Cancel Active Trip (4.9)** now says when a passenger who was aboard pays for the part she rode (breakdown, accident or emergency past 25 % of her route: `PAID`, `price.totalPiastres` is the reduced amount) and when she doesn't (`WAIVED`, price stays the full seat). No behaviour changed. |
| 2026-11-14 | 🧳 **Trips (passenger) asks.** 🔴 **Privacy fix:** `cancelledReason` is now **always a code** (table in 4.7); the driver's typed reason never reaches the passenger. The author reads their own text in `cancelledNote`. Bookings gain `commitment`, `tripCancelReason`, `wasAboard`. **6 new endpoints:** `GET /seat-offers/{offer}`, `POST /seat-offers/groups/{group}/accept` and `/decline`, `GET /change-proposals/{proposal}`, and the staging-only `POST /testing/seat-offers/{offer}/close` and `POST /testing/notifications`. Offers gain `source`, `isPreviousPassenger`, `commitment`, `offerGroupId`, `daysMask`, `closedReason`, `passedPointLabel`, `stillWaiting`, `pickup.estimatedLocal`, `dropoff.estimatedLocal`; `offer.closed` carries `closedReason` and `stillWaiting` and is sent in more cases. An open offer now closes when its day is cancelled, its run is stopped, or she leaves the waiting list. `GET /change-proposals?bookingId=`. `waitlist_cleared_by_change` carries `seatRequestId` and `changeProposalId`, and its text names the driver (it showed `:name`). `POST /commutes/{commute}/seat-requests` takes `alternativeForBookingId` and fills the points. |
| 2026-11-14 | 🧾 **Vehicle and reliability findings.** **2 new endpoints:** `POST /account/reliability/groups/{groupId}/appeal` and `/evidence`. 🔴 **A grouped act is appealed once:** appealing or adding evidence to any event with a `groupId` applies to every event in the group, and one staff decision decides them all. `GET /ratings/about-me` rows gain `report: { id, status } \| null`. `DELETE /testing/driver/vehicles/{vehicle}` no longer counts archived commutes. A vehicle's `suspensionReason` stays a code (`registration_expired` · `report`); the staff's text is never sent. |
| 2026-11-13 | 📄 **New: `GET /content/{key}` (4.18).** Help, support contact, terms and guidelines as staff write them on the dashboard, in Arabic and English, with a `version` that goes up on every save. |
| 2026-11-13 | 📣 **Two new inbox notification types, no new endpoint.** `announcement` (staff to everyone, passengers or drivers; may carry `data.link`) and `staff_message` (staff to one member). Both arrive through `GET /notifications` like any other row, already in the member's language, and are never pushed. Show them with the generic inbox card. |
| 2026-11-13 | 🔎 **Place search.** `GET /places?q=` now finds a place wherever it is: with `lat`/`lng` it is ranked (name starts with `q` → contains `q` → area only, nearest first in each, then most used) instead of cut to 5 km. `radiusMetres` with `q` still limits by distance when you send it. New `limit` (1–20). `city` and `district` now follow `Accept-Language`. `q` also matches the city, English area names and Arabic spelling variants. |
| 2026-11-12 | 🐞 **A-9.** A late approval of a moving-car request now always carries `error.fields.expiredAt`, also after the minute sweep marked it expired (then with `error.fields.status: ["EXPIRED"]`). Any other `SEAT_REQUEST_NOT_PENDING` now names the request's `status`. |
| 2026-11-12 | 🧩 **Backend asks of 2026-11-12.** **Fixed:** a proposal for every future weekday stayed `PENDING` after a recurring rider accepted: her one answer now counts for all her affected days, so it applies at once. **New** push to the driver: `seat_counteroffer_accepted`. **Reachability** of a live request is now measured along the commute's **published** route. Three staging-only calls (4.17): `POST /testing/trips/{trip}/position`, `POST /testing/driver/vehicles/{vehicle}/approve` and `/reject`. Documented: what sends `driver_heading_to_you`, and that bookings are never `EXPIRED` or `PENDING` today. |
| 2026-11-11 | **Push is live on staging (FCM).** Every push's `data` now also carries `type` and `category` (the inbox's values) next to the ids, so a tap can open the right screen. Send the FCM token as `device.pushToken` at sign-in and on refresh via `PATCH /account/devices/current/security` (4.14). |
| 2026-11-11 | 💳 **B-13, second part.** `GET /account/debt` sides gain **`openDisputes`** and **`suspensionOnHold`**: PAY-19 holds a debt suspension while a dispute is open, and the app can now see which one. **Fixed:** a dispute on a run somebody **drove** no longer holds their **passenger** debt suspension (and a passenger's own dispute doesn't hold their driver debt). |
| 2026-11-11 | 🐞 **B-13 and a 500 on completion.** Confirmed the rule: a passenger's 14 days run from the day the fee was charged, also while it rides on an upcoming booking (PAY-17); `oldestUnpaidAt` can no longer be `null` while she owes money. **Fixed:** `POST /trips/{trip}/complete` answered `500` on staging when the run had two or more confirmed passengers. |
| 2026-11-11 | 🧪 **B-12: moving a later run onto today.** `POST /testing/trips/{trip}/departure` no longer answers `500` when the commute already has a run that day: a scheduled one swaps days (`swappedTrip`), a finished one moves back a day, one underway answers the new **`409 TRIP_DAY_TAKEN`** (4.17). A recurring approval's `skippedDays[]` gains **`code`**, the exact refusal; `unavailable` means `BOOKING_ALREADY_BOOKED` or `BOOKING_DEADLINE_PASSED`, never the 12-hour lock (4.7). |
| 2026-11-11 | 🐞 **Fixes from the Patrol run (B-1 → B-11).** A no-showed booking now ends **`NO_SHOW`** (not `COMPLETED`) when the run completes or is called off. Approving a pickup change writes her `label` onto `meetingPoint`. "Ride Again Regularly" after a finished trial is accepted (the trial's request becomes `ENDED`). Live-share links end at her drop-off (and any other end of her ride) and the driver's when the run ends; new `endedAt`. The driver can call the next pickup from `EN_ROUTE` before opening navigation. **`POST /trips/{trip}/cancel-active` accepts `PREPARING`.** The fee line now follows bookings made or cancelled after the fee. The Friday test call adds the +10 % late fee on repeated runs. **New `422 COMMUTE_OVERLAPS`** on publish (COM-36, 30 minutes). Home shows **one** card per multi-day cancellation (`nextJourney.sameCancellation`) and `seen` clears all its days. `rating_due_riders` reaches the driver when everybody was dropped off before completion, with `riderCount`. |
| 2026-11-11 | 🧪 **Test calls for the full-flow Patrol test.** **11 new staging-only endpoints** (4.17): confirm or reject a payment, end a wait now, run the Friday deadline and age debt, suspend and reinstate the account or the car, set a licence or registration expiry, age a booking, run a scheduled job, and seed past offences. **Fixed:** a location point stamped in the same second as the newest one moves the car again. |
| 2026-11-11 | 🧩 **Backend asks of 2026-11-11.** **7 new endpoints:** `POST /pickup-requests/{pickupRequest}/keep-current` (status `ALTERNATIVE_DECLINED`, push `pickup_change_alternative_declined`), `GET /search/commutes/browse`, `POST /commutes/{commute}/dropoff-preview`, `PATCH /seat-requests/{seatRequest}`, and the staging-only `POST /testing/driver/approve`, `DELETE /testing/account`, `POST /testing/trips/{trip}/departure` (4.17). **`stopsBeforeYou`** on `GET /trips/{trip}/location` and `nextJourney.live`. **"I've arrived" without `lat` / `lng`** uses the last point under 2 minutes old; new `409 NO_RECENT_LOCATION`. `GET /account/debt` gains `instapay`, set by staff in the dashboard. `GET /safety/live-shares` takes `?tripSessionId=`. 🔴 A car edit under review answers **`409 VEHICLE_LOCKED`** instead of `DRIVER_APPLICATION_LOCKED`. `addedMinutes` is now measured against a route from the same engine, so a far point no longer reads +0. |
| 2026-11-10 | 🗺️ **Maps redesign.** **Pickup requests** (4.8) carry `commuteId`, `commuteGroupId`, `tripId`, `bookingId`, `currentPoint`, `proposedPoint.label` (area until approved) and `alternativePlace`; the driver's list adds `passenger {id, publicFirstName, avatarPath}`; both lists filter by `status`, `commuteId`, `commuteGroupId`, `seatRequestId`. Five new pushes: `pickup_change_requested`, `_approved`, `_alternative`, `_rejected`, `_alternative_accepted`. **`navigation-route`**: live `etaAt` once the run starts, `arrivedAt` per pickup, `DRIVER_START` reached at the start, `nextStopIndex`, `nextStopDistanceMeters`, `etasAreLive`. **`GET /trips/{trip}/location`**: `pickupEtaAt` and `carToPickupPolyline` for the passenger; a late batch no longer moves the car back. `/home` → `nextJourney.live.pickupEtaAt` uses the same live time; `nextJourney.dropoff` gains `lat`, `lng`, `isExact`. **`GET /commutes/{commute}/public`** gains `detourTiers`. |
| 2026-11-10 | 🧪 **Patrol run gaps (B1–B10).** **`GET /driver/home` → `unreadNotifications`**, same as on `/home`. 🔴 **`nextStep` is `ROLE_SELECTION`** on every launch call once the profile is saved and no role is chosen (AUTH-02); it used to answer `BASIC_PROFILE`. 🔴 **`POST /trips/{trip}/no-show` needs the arrival and the end of the grace:** `409 NO_ARRIVAL_MARKED` with no arrival marked, `409 NO_SHOW_TOO_EARLY` with `fields.expiresAt` during the grace. **Bookings** gain `tripDate` (every row, approve included) and, on `GET /bookings/{booking}`, `vehicle {make, model, colour, seats, plateNumber}` once `CONFIRMED`. 🔴 **`DELETE /commutes/{commute}` and `POST /commutes/{commute}/pause` refuse while a run is live:** `409 COMMUTE_TRIP_IN_PROGRESS` with `fields.tripId`; end it with Cancel Active Trip first. New **`GET /seat-requests/{seatRequest}`**. `GET /search/commutes` takes `true` / `false` for `womenOnly` and `wantsReturnTrip`. `PUT /commutes/{commute}/schedule` takes `HH:MM` or `HH:MM:SS`. The `kind` table (which driver answer fits which request) is in 4.7. |
| 2026-11-09 | 💬 **Chat gaps.** **2 new endpoints:** `POST /bookings/{booking}/typing` and `POST /seat-requests/{seatRequest}/typing`, with the new `chat.typing` socket event (6.3). Both `GET .../messages` now return `meta.otherParty` (the other person's card and `role`) and `meta.commute` (route labels and `departureAt`). The booking thread also returns `meta.seatRequestId`. Both threads return `meta.events`, the system lines ("Booking confirmed", "Picked up · 07:06"…), and the new `chat.event` socket event sends the ride moments live. Chat is now kept 90 days instead of 12 months (TRIP-28). |
| 2026-11-08 | 🚦 **The driver application goes to review by itself (D-0047).** When the last of the 5 items arrives, the backend sends the application, and any uploaded-but-unsent ID or selfie, to review. Remove the Submit button; `POST /driver/application/submit` still works and is idempotent. A replaced rejected item sends the application straight back to review. |
| 2026-11-05 | 🧪 **Omar's and Ahmed's staging accounts are now full on both sides** (driver and passenger, with trips on the days ahead): see "Accounts seeded on staging" in 2.1. No API change. |
| 2026-11-05 | 🛣️ **Create Commute gaps.** **2 new endpoints:** `GET /commutes/options` and `GET /commutes/{commute}/route-preview`. 🔴 **Behaviour changes:** the form and its drafts no longer need a verified identity, and only publishing and running a commute do (PROF-19), so `GET /commutes` and `POST /commutes` no longer answer `VERIFICATION_REQUIRED`. Every field on `POST /commutes` is optional, `vehicleId` and `seatsTotal` can be `null` on a draft, and `vehicle` is a new `missing[]` value. `allowsCustomPickup` defaults to `true`. `startDate` and `endDate` are optional. New `weekdays[]` on a commute, `?status=` on `GET /commutes`, and `DELETE` works on a draft. New error `COMMUTE_ROUTE_UNAVAILABLE`. `GET /driver/vehicles` answers an empty list, not `404`, before the driver has a profile. Publish refusals corrected. |
| 2026-11-05 | 📝 **Create Commute round 2.** New `createdAt`, `updatedAt` and `formStep` on a commute. New `weekStart[]` on `DRIVER_COMMISSION_OVERDUE`. `PUT /commutes/{commute}/route` recalculates the estimated departure. Drop-offs too far from the road are now refused, and every far stop is listed. 🔴 A suspended driver can no longer edit a draft. New demo states `CC-WINDOW-PASSED`, `CC-PENDING-REVIEW` and `CC-DRIVER-REJECTED`. |
| 2026-11-05 | 🗓️ **Weekday rows.** Every commute with a schedule now has `weekdays[]`, filled by a migration where it was empty. `DRIVER_NOT_ELIGIBLE` has its own message for a suspended driver. |
| 2026-11-05 | 🔧 **Create Commute follow-ups.** New `rejectionReason` on `GET /driver/vehicles`. `DRIVER_LICENCE_EXPIRED` on publish no longer shows a raw `:days`. New demo states `CC-CAR-NO-AC` and `CC-MAN-DRIVER`. |
| 2026-11-05 | 🧭 **Create Commute answers (D-0034).** 🔴 **Behaviour changes:** detours now have two tiers with no km cap, and `tier` and `extraMinutes` are new on the inbox `impact`, `counteroffer-options`, `pickup-preview` and search. A request beyond them answers `PICKUP_DETOUR_TOO_LONG`, whose fields changed; `maxDetourMinutes` is now 30, and `maxDetourKm` and `runTotalKm` are gone. New `detourTiers` on `GET /commutes/options`. New errors `COMMUTE_AC_NOT_AVAILABLE` and `WOMEN_ONLY_NOT_ALLOWED`. `rules.ac` on results follows the car, and the `ac` search rule filters on the car. New cancel reason `pickup_moved_earlier`. New notifications `pickup_moved_earlier`, `commute_archived` and `waitlisted_commute_ended`. New `missing[]` values `vehicle_under_review` and `vehicle_rejected` on a draft. Commutes renew by themselves. |
| 2026-11-04 | 📥 **Driver Requests gaps.** **3 new endpoints:** `/driver/waitlist` (removed 2026-11-29), `GET /driver/seat-offers` and `GET /driver/seat-requests/{seatRequest}/counteroffer-options`. `GET /driver/seat-requests` takes `?status=` and each row gains `tripDate`, `departureLocal`, `originLabel`, `destinationLabel` and `impact`. `route-preview` gains `impact` and now previews the next **requested** weekday. Waiting-list rows gain `tripDate`, `originLabel`, `destinationLabel`, `pickup.label`, `dropoff.label`, `availableToday` and `offer`. 🛑 `joinedWaitlistAt` on a waiting-list row is now when she was added to the list, not when she asked, and matches the seat-request shape. |
| 2026-11-04 | 🚗 **Driver Home round 2.** New `pausedCommutes` and `pausedCommuteReasons` on `GET /driver/home`. 🛑 Car items of a suspended driver read `suspended`, not `action_needed`. 🛑 A licence waiting on an application that was rejected or withdrawn reads `in_progress`, not `under_review`. |
| 2026-11-04 | 🪪 **The licence follows the application.** `POST /driver/application/submit` now sends the licence to review, and approving the driver approves it with the typed date, so `licenceExpiresAt`, `expiring` and `renewal_required` work and an approved driver reads 5 of 5. A reviewer's rejected licence blocks approval until replaced. **Days of a paused commute are gone from `nextRun` and `laterThisWeek`**, and the lateness sweep skips them. `demo:driver-home-states` gains `--state` and `--phone`, and covers every state in `FLUTTER_DRIVER_HOME_RESPONSES.md` (removed 2026-12-02, in git history). |
| 2026-11-04 | 🚗 **A reviewer can reject the car's registration or details on their own.** `GET /driver/verification` returns the reason on that item, and `actionItem.key` is `vehicle_registration` or `vehicle_details` instead of `application`. `driver_item_rejected` now also carries those two `itemKey`s. Replacing the item clears the reason and returns the application to `DRAFT`; until then, submit lists the item in `missing` (4.4, 4.14). |
| 2026-11-04 | 🚗 **Driver Home gaps (DH-1 → DH-17).** `GET /driver/home` is additive except where noted: `verification`, `expiredRun`, `waitlist.count`; on `nextRun`: `phase`, `promisedArrivalAt`/`Local`, `startedAt`/`Local`, `canStart`, `startOpensAt`/`Local`, `startDeadlines`, `waitlistCount`; `waitlistCount` on `laterThisWeek[]`; `rejoinedWaitlist` on `notices[]`. 🛑 **Behaviour:** a run not started stays on `nextRun` past its departure until it expires. 🛑 `overall` is `under_review` only once submitted; a complete draft stays `in_progress`, and car items read `in_progress` until then. A rejected car or application reads `action_required`. `GET /driver/verification` gains `actionItem` and `suspensionReason`. The licence date falls back to the typed one once approved. `capabilities` is backfilled from `registeredRole`, and a passenger who adds driving keeps `PASSENGER`. New `php artisan demo:driver-home-states` for test accounts. |
| 2026-11-04 | 🛑 **An expired licence and a driver suspension now stop upcoming trips (COM-26, PROF-20, PROF-27, D-0018).** A daily sweep moves a driver whose licence has expired to `EXPIRED_DOCUMENTS` and `renewal_required`, pauses every published commute (`pausedReason: licence_expired`) and cancels upcoming seats, inside the 12-hour lock too, with no fee; riders go back on the waiting list. Resume, publish and start answer `422 DRIVER_LICENCE_EXPIRED` until the renewed licence is approved. Staff can now suspend a driver from the dashboard: same cancellation, with the new `pausedReason: driver_suspended`. New notifications `driver_licence_expired` and `driver_suspended`. `rejectionReason` on a suspended application holds the staff member's words (4.4, 4.14). |
| 2026-11-04 | 📷 **Document uploads over about 16 KB no longer fail with a 500 (F2-1).** nginx could not write a large request body to its temp folder, so any real photo failed on `/account/verifications/{type}/documents` and `/driver/vehicles/{vehicle}/documents` before reaching the application. Errors nginx raises itself on `/api/*` (`413`, `500`, `502`, `504`) now use the standard error envelope with `PAYLOAD_TOO_LARGE` or `SERVER_ERROR`, in the language from `Accept-Language`. |
| 2026-11-02 | 🧾 **Trips tabs (TRIPS-12 → 18).** `GET /seat-offers` items now carry the card: `originLabel`, `destinationLabel`, `driver` (person), `vehicle` (make, model, colour), `pickup.label`, `dropoff.label`, `promisedArrivalLocal`, `conflictingBookingId` (TRIPS-13). Seat requests carry `commute.commuteGroupId`, `joinedWaitlistAt` (TRIPS-12), `pausedAt` and `pausedUntil` (TRIPS-22). Bookings carry `trip.promisedArrivalAt/Local` (TRIPS-20) and `membership` (TRIPS-21); groups carry `maxPauseDays` (TRIPS-22); attendance rows carry `isMe` (TRIPS-23). `?status=` filters on `GET /seat-requests` and `GET /seat-offers` (TRIPS-14). New `GET /bookings/{booking}/cancel-preview`, her cancel fee before she confirms (TRIPS-18). New `PATCH /bookings/{booking}/pickup-note` and `pickupNote` on the booking (TRIPS-17). The commute-demand response is documented in full, with the rule keys confirmed (TRIPS-16). |
| 2026-11-03 | 🧭 **Discover follow-up.** `meetingPoint.address` and `dropOffPoint.address` follow `Accept-Language` when the point is a catalogue place (search, `/matches`, Home); a driver-typed point stays as typed. `GET /matches` rows carry `demandTitle`. `score` on `/matches` is the stored integer total (documented beside search's object). `promisedArrival*` is `null` when the driver set no promised arrival for that weekday — show the estimate (`dropOffPoint.estimatedArrivalLocal`) as approximate then. |
| 2026-11-03 | 👤 **`user.gender`** (`woman` · `man` · `null`) and **`user.canChooseWomenOnly`** on `/auth/me` and every response with her own `user` object: show the Women-only chip only when `true`. Another person's gender is still never returned. **`GET /search/commutes` takes the same input as a demand:** `HH:MM` times, `maxWalkMinutes` / `maxDetourMinutes` optional (10 / 15), and all 7 rule keys. Old demands with `audiencePreference: women_only` and `womenOnly: false` were brought into line (a woman's become `womenOnly: true`; anyone else's go back to `any_verified`). |
| 2026-11-03 | 📌 **Commute demand gaps.** New `GET /commute-demands/{demand}`. The list leaves out deleted demands. `409 DEMAND_EXISTS` for a duplicate. Same From and To → `422`. `maxWalkMinutes` / `maxDetourMinutes` optional (10 / 15). `HH:MM` accepted. **The time window is her pickup time, widened by `flexibilityMinutes`** (search too). `womenOnly: true` only, women only. Resume and edit refresh `expiresAt`; an expired demand comes back. Labels follow `Accept-Language` when the end is a catalogue place, and a resolved label keeps its `placeId`. `matchCount` is right in the `201`. **`php artisan places:seed-greater-cairo`** adds 26 Greater Cairo places. |
| 2026-11-03 | 🎵 **New rule key `music`** ("Music on") everywhere rules are accepted and returned: a commute's rules, search `rules[]`, demands, comfort preferences. **`meetingPreference` is optional** on `POST /commutes/{commute}/seat-requests`: left out, it is `landmark` for a driver's suggested pickup (`pickup.suggestionId`) and `custom` for her own pin. |
| 2026-11-03 | 🧭 **Match gaps — additive.** `GET /commutes/{commute}/public` gains `requestEligibility {canRequest, reason}` and `upcomingTrips[].pointTimes[]`. `rules` is always an object (`{}` when empty) on the detail, search, `/matches` and `/home`. **Area names and car colours follow `Accept-Language`**: `route.start/end.label`, `vehicle.colour`, and `originLabel` / `destinationLabel` when the point is a catalogue place; driver-typed labels stay as typed. |
| 2026-11-01 | 🔎 **Discover gaps (DISCOVER-1 → 15) — all additive, nothing renamed or removed.** **2 new endpoints:** `GET /commutes/{commute}/public` — the commute as a passenger reads it: suggested `pickups[]` / `dropoffs[]` with the `id` a seat request takes as `suggestionId`, `schedule.daysMask`, `upcomingTrips[]` with seats left, rules, car, driver, and the route **trimmed ~1 km at each end with area names only** until she holds a confirmed seat (4.6) — and `DELETE /me/recent-searches/{search}` to remove one row. **Search results** gain `promisedArrivalAt/Local`, `dropOffPoint`, `daysMask`, `originLabel`/`destinationLabel`, `meetingPoint.estimatedAt/Local`, and per day `myStatus` (`none` · `pending_request` · `counteroffered` · `waitlisted` · `booked`) and `overlapsBooking`; `otherDays[]` gain `departureLocal`. `vehicle.tier` / `hasAc` and `rules` are confirmed on every result. **`person.ratingCount`.** **Recent searches** keep `label` / `placeId` on each end (send them with the search; otherwise the nearest catalogue place names it). **Demands** take and return `label` / `placeId`, `womenOnly`, `rules`, `tier` — and their alerts now honour them — plus `matchCount` (this week). **`/matches`** rows carry the whole match-result shape. **`GET /places`** with `lat`/`lng` and no `q` is the reverse lookup for a dropped pin: nearest first, with `distanceMetres`. **Seat requests** (her own view) gain the points' times and a `commute` summary; the shape is documented in full. **`pickup-preview`** returns `estimatedPickupAt/Local` (optional `scheduledTripId`); **bookings** return `pickupEta/Local`. 🔴 **The seat price is `seatPricePiastres` everywhere** — this file said `pricePerSeatPiastres` in four places the API never used; that name is now sent beside it as a deprecated alias. |
| 2026-11-01 | 🕘 **No booking deadline, and the waiting-list flow written down (follow-ups 1.1–1.5, 2, 3, 6).** 🛑 **The 21:00-the-night-before cut-off is gone** (R-5): a day takes requests until it leaves, `bookingDeadlineAt` is **removed** from the scheduled-trip shape, and `BOOKING_DEADLINE_PASSED` now only means the day has departed. **New notification `waitlist_application_received`** to the driver when a request lands on a full day (it used to be `seat_requested`). The waiting-list cap (10, `BOOKING_WAITLIST_FULL`) is now an **admin setting**. 4.7 now documents what was already built: `kind` (`seat_request` / `waitlist_application`) and `hasOtherConfirmedCommute` on the driver's inbox, `/waitlist` as the yes to an application, **requests never expire**, one seat per passenger per time slot (`BOOKING_ALREADY_BOOKED` + `overlapsBookingId`), women-only commutes visible to everybody with `403 SEAT_REQUEST_WOMEN_ONLY`, and the new seat-request statuses. 4.5: deleting a commute cancels **every** upcoming day, booked ones too. 4.12: the block preview's `feePiastres` / `reason` are **real** (they said "always 0"). 4.14: one table of every notification type, including the commission, coupon and +5/+10 "driver late" ones. No new endpoints. |
| 2026-11-01 | 🧾 **My reports (HISTORY-8, HISTORY-10, HISTORY-11).** New **`POST /incidents/{incident}/appeal`** `{ reason }` — one appeal, a second only with a new file, 48 hours from the decision (D-0021); the report becomes **`APPEALED`** and goes back to the queue; refusals are `422` with `error.fields.appeal` (`NOT_DECIDED` · `NO_APPEALS_LEFT` · `APPEAL_WINDOW_CLOSED` · `NEW_EVIDENCE_REQUIRED`). Reports now carry `appeal { count, appealableUntil, needsNewEvidence }`, and evidence can be added to a decided report while it can still be appealed. `GET /incidents?bookingId=` filters to one journey. Confirmed: `id` and `createdAt` on every report, newest first, a late report is `409 REPORT_WINDOW_CLOSED`; `evidenceCount` on the list was always `0` and is fixed. 183 endpoints after merging main. |
| 2026-11-01 | ⭐ **Rating edits (HISTORY-5 → HISTORY-7).** `PATCH /ratings/{rating}` changes only the fields sent: `"comment": null` clears it, a left-out `comment`/`tags`/`stars` is unchanged (before, a left-out comment was wiped and `stars` was required). Confirmed and pinned: stars-only `canceled_booking` feedback → `201`, a comment or tags on it → `422 VALIDATION_FAILED` on the field; rateable = `COMPLETED`, `ENDED_EARLY`, and the passenger's feedback on `CANCELLED_BY_DRIVER` — every other status `422 TRIP_NOT_RATEABLE`. No delete endpoint (B-3). |
| 2026-11-06 | 🔒 **Driver answers (D-0035, D-0036).** 🔴 **The schedule lock is 12 hours, not 16.** Read `lockHours`. Driver-cancel fee tiers stay 16h / 10h. `PUT /commutes/{commute}/schedule` needs an arrival on every day: `422 COMMUTE_ARRIVAL_REQUIRED`, and a sent `departureTime` is ignored. A recurring approval skips days that are full or would break the arrival: `skippedDays[]` has `date` and `reason` (`full` · `breaks_arrival` · `unavailable`), and full and breaking days go on her waiting list. New notifications: `pickup_time_changed`, `seat_approved_partly`, `vehicle_registration_expired`, `vehicle_suspended`, `vehicle_reinstated`. Vehicles add `suspensionReason` and `registrationRenewalSubmittedAt`. `driver_item_expiring` now covers `vehicle_registration`. An approved driver can upload a renewed registration. Verification items are all `suspended` when the driver or account is suspended. The departure no longer moves later when a passenger leaves. |
| 2026-11-06 | 🛣️ **Live run fixes.** `check-in` and `no-show` now mark the pickup stop reached, so Call moves to the next passenger. A late `exit-without-fee` sets attendance to `CANCELLED`, removes her stops from the route, and is refused once she is aboard. Attendance rows add `bookingStatus`. `GET /ratings/pending` includes ended-early rides. |
| 2026-11-05 | 🚙 **Driver Commutes.** New: `GET /driver/trips`, `/driver/bookings/{booking}/cancel-preview` (removed 2026-11-29), `/driver/bookings/{booking}/replacement-offer` (removed 2026-11-29), `PATCH /driver/commutes/{commute}/seats`. `GET /driver/bookings` takes `commuteId`, `tripId` and `status`. A proposal with nobody affected now applies at once, and `CHANGE_PROPOSAL_NOBODY_AFFECTED` is gone. Proposal passengers have pickup times before and after. |
| 2026-11-01 | 🧾 **Trips history (HISTORY-2, HISTORY-4).** `GET /my-bookings?scope=past` (finished, newest journey first) and `?scope=upcoming` (open, soonest first), paged on the filtered list; no `scope` is unchanged. Every booking on `/my-bookings` and `/bookings/{booking}` carries `myRating` — your own rating or `null`, never the other side's. A rating's `editableUntil` now matches what `PATCH` accepts: `null` once the deadline passed, and kept on visible `canceled_booking` feedback. |
| 2026-11-01 | 🧾 **Trips history (HISTORY-1, HISTORY-9).** Every booking on `GET /my-bookings` and `GET /bookings/{booking}` now carries `commuteId`, `originLabel`, `destinationLabel` and `driver` (a `person`, first name only); the pickup and drop-off are the existing `meetingPoint`/`dropoffPoint`, fuzzed unless confirmed. New report category **`safety_concern`**, ranked **high**; `false_arrival` is live. |
| 2026-11-01 | 🏠 **Home covers every passenger state (HOME-1 → HOME-10), additively.** `nextJourney` now also returns a journey that **ended on her today** (cancelled by the driver, expired, exited, completed-not-rated) and a past ride awaiting her rating when nothing is upcoming. New on it: **`phase`** (`scheduled` · `driver_en_route` · `driver_arrived` · `on_board` · `driver_delayed` · `cancelled_by_driver` · `expired` · `exited` · `completed`), `daysMask`, `pickup{label, at, local, lat, lng, isExact}`, `dropoff{label, promisedArrivalAt, promisedArrivalLocal}`, `live{…}` (poll every 30 s while not null), `canLeaveWithoutFee` (→ `POST /bookings/{booking}/exit-without-fee`), `endedAt`, `alternatives[]` (≤ 2), `completedAt`, `canRate`. New on `/home`: `unreadNotifications`, `demandAlert`; on `topMatches[]`: `demandTitle`, `seatsAvailable`, `driver.completedTrips`; on `savedSearches[]`: `lastSearchedAt`. **One new endpoint, `POST /matches/{match}/opened`** — call it when she taps a match, or `demandAlert.newMatchesCount` never goes down. Nothing existing changed meaning. |
| 2026-11-01 | 🚗 **Driver verification: any order, selfie required, registration sides, and per-item notices (F2-1, F2-2, F2-4, F2-14, F2-15).** The application, licence and vehicle endpoints **no longer need an approved ID** — the five items go in any order as drafts; `identity_not_verified` is gone from `GET /driver/eligibility`. Submit needs all five sent (`missing[]` can now list `government_id` and `selfie`); staff approval needs the ID **and selfie** approved. New vehicle document types `registration_front` / `registration_back` (the single `registration` still counts); insurance and inspection never block. Notifications (driver only): `driver_item_approved`, `driver_item_rejected` (`itemKey`, `rejectionReason`), `driver_verified` (once; **replaces** `driver_documents_approved`), `driver_item_expiring` (**replaces** `licence_expiring`) (4.4, 4.14). |
| 2026-11-01 | 🗑️ **Account deletion, the store-review sign-in, and the SMS transport (F1-4, F1-1, F1-6).** New: `GET /account/deletion` (may she delete, and why not) and `DELETE /account` — refused with `409 ACCOUNT_HAS_DEBT` / `409 ACCOUNT_HAS_TRIP_IN_FEE_WINDOW`; otherwise her trips are cancelled for free, every session ends, and she is anonymised (4.2). Public web page `{host}/delete-account` for Google Play. Server-side only: one store-review number with a fixed code works in production (`RAFEEQ_REVIEW_PHONE` / `RAFEEQ_REVIEW_OTP`, nothing for the app to build), and a real SMS transport is ready for the provider (`RAFEEQ_OTP_DRIVER=http`). |
| 2026-11-01 | ❓ **"Did you ask to get off here?" (TRIP-20, PAY-28)** — new `POST /bookings/{booking}/early-drop` and the `early_drop_check` notification; bookings now return `feeLinePiastres`, `feeLineReason` and `earlyDrop`. A `false_arrival` report puts her no-show on that booking under review (TRIP-17). Staff now settle the money of payment disputes (PAY-31, PAY-32) and women-only misuse (PAY-47, the man is suspended until he pays) from the safety desk. |
| 2026-11-01 | 🚗 **Driver fees (PAY-23 → PAY-29, C-5 → C-10).** New: `/driver/bookings/{booking}/cancel` (removed 2026-11-29) (remove one passenger), `/trips/{trip}/cancel-preview` (removed 2026-11-29) and `/commutes/{commute}/cancel-preview` (removed 2026-11-29) (the fee before he confirms), `POST /account/debt/entries/{entry}/appeal` (48h). Cancelling seats costs the driver by notice (16h+: 0 · 10–16h: 10 % · < 10h: 25 %) on one passenger, Cancel today, pause, delete, a new car and a block; ending a run that set off 100 %; never coming 50 %; a passenger leaving because he was late 25 %. After a breakdown, accident or emergency a passenger aboard pays the share of her route past 25 %; otherwise nothing — her booking's `paymentStatus` is the new `WAIVED`. `PATCH /bookings/{booking}/cancel` now applies the fees. End early is the full fare. |
| 2026-11-01 | 💸 **Passenger fees (PAY-20 → PAY-22, TRIP-26, SAFE-11).** Three counters — `NO_SHOW`, `LATE_CANCEL`, `LATE_BOARDING` — each with its ladder and a 90-day reset; `MISSED_COMMITMENT` is history only. Warnings now carry `feePiastres`, `feeStatus`, `appealBy`. A late cancel's fee waits for departure and is dropped if the seat is refilled. Appeals close after 48 hours (`APPEAL_WINDOW_CLOSED`). `away` on the group attendance cancels that day. |
| 2026-11-01 | 💳 **Debt and paying it (PAY-08 → PAY-17, PAY-34, PAY-45, PAY-46).** the old `/driver/balance` is gone; `GET /account/debt`, `GET /account/debt/statements` and `POST /account/debt/payments` replace it. Two sides per person (driver commission due Friday 23:59 Cairo; passenger fees on the next trip), no amount cap, +10 % once after the Friday, driving suspended after the second Friday, booking suspended after 14 days or over 200 EGP (`RIDING_SUSPENDED_FOR_DEBT`). Paying is "I paid" with an InstaPay reference that staff confirm. Section 4.16. |
| 2026-10-31 | 🛡️ **Feature 03 safety, reliability and push (X-3, X-4, X-6, X-7, §8).** **Block:** new **`GET /safety/blocked-users/preview?userId=`** → `{bookingsToCancel, feePiastres, reason}`, and `POST /safety/blocked-users` now **cancels every upcoming booking the two share**, as the blocker (fee 0 today); the blocked person only sees a `booking_cancelled`. The id to block is **`otherPartyUserId`** on the booking (and `passengerUserId` on the driver's attendance rows) — `null` until the journey is over. **Reports:** four new categories (`false_arrival` · `dropped_early` · `women_only_misuse` · `abusive_review`) and a **24-hour window** after the journey ends — `409 REPORT_WINDOW_CLOSED`; no window without a `bookingId`; **no audio** yet (Q-007). **Trusted contacts: 3, not 5** (existing ones are kept). **Reliability:** 90-day window and the partners' weights (table in 4.2), new kinds `DRIVER_LATE` and `PASSENGER_LATE`; still gates nothing. **Push:** FCM HTTP v1 is built and switched on per server; eight new notification types (4.14). |
| 2026-10-31 | 📍 **"I've arrived" is checked by GPS, per passenger (TRIP-10, TRIP-11), the "+2 min" is gone (TRIP-11, B7), and Cancel Active Trip takes a reason category (TRIP-22).** `POST /trips/{trip}/status` with `AT_PICKUP` now needs `bookingId`, `lat`, `lng`, and so does `POST /trips/{trip}/wait-timers`: both are refused with **`409 NOT_AT_PICKUP`** (`error.fields.distanceMeters`) unless the car is within 150 m of that passenger's pickup, and both start her grace — which now runs from the **later** of the arrival and her pickup time (`graceStartsAt`, `arrivedAt`, `arrivalDistanceMeters` on the timer; `extendedSeconds` is gone). 🛑 **The `.../wait-timers/{timer}/extend` endpoint was removed** — every passenger gets the same grace. `POST /trips/{trip}/cancel-active` takes `reason` as `breakdown` · `accident` · `emergency` · `other`, plus an optional `note`; free text in `reason` is now a 422. |
| 2026-10-30 | 🛑 **`POST /trips/{trip}/cancel-active` — the driver stops a run that has already set off (v5 §123–125), and `GET /bookings/{booking}/alternatives` — "find another commute" (§126–128, §441).** Until now there was no lawful way to end a journey that had gone wrong: "cancel today" refuses once the car has moved — correctly — so a driver whose car broke down on the Mehwar could drive it anyway or abandon people while the system insisted the trip was in progress. **`reason` is required** on the new endpoint, because it carries the heaviest weight in the reliability ledger and she can appeal it. 🔴 **The two groups of passengers are not the same and your screens must not treat them so:** whoever was **in the car** ends `ENDED_EARLY` **keeping her attendance** — the part she rode happened — while whoever was **never collected** ends `CANCELLED_BY_DRIVER`; `meta.endedEarly` and `meta.cancelled` give you the counts, and each group gets a different notification. Nobody is charged either way; freed seats are offered to **nobody**. 🔴 **The alternatives list books NOTHING** — v5 says so twice — and `meta.origin.kind` tells you where the server searched from (`WHERE_THE_CAR_STOPPED` · `LAST_STOP_REACHED` · `AGREED_PICKUP` · `AGREED_PICKUP_UNVERIFIED`), which decides your caption. It is readable **while her booking is still `CONFIRMED`**, so she can look before she gives up a seat on a driver who has not come (§241). ⚠️ **Do not build a "where are you?" step** — v5 §129 forbids a safe-stop picker. ⚠️ **And a hole that is now closed:** `POST /trips/{trip}/status` accepted `CANCELLED` and the state machine allowed it from `PREPARING` and `EN_ROUTE`, so one ordinary request marked a run cancelled while every booking on it still read `CONFIRMED`, seats still counted as taken, and no passenger was told. It now refuses with `TRIP_INVALID_TRANSITION` and `error.fields.use` naming the right endpoint. |
| 2026-10-30 | 🚗 **A car that is already moving can be asked for a seat — v5's active-ride request.** **Same endpoint**: send `scheduledTripId` for a run that has set off and you get one, with **no flag you send** (the circumstances decide, not the client). Two differences, both for the separate sheet v5 draws on the driver's side: **`requestedDuringRide: true`** on the seat-request shape, and **`expiresAt` three minutes out** — v5 says this is the **only countdown left in the product**. The clock is real on the server: approval reads `expiresAt`, so a late tap answers `409 SEAT_REQUEST_NOT_PENDING` with `error.fields.expiredAt`. Two new refusals: `SEAT_UNAVAILABLE` + `duringRide: ["NOT_ACCEPTING"]` when the driver turned the toggle off for that morning, and **`PICKUP_UNREACHABLE`** + `error.fields.reachability` — `already_passed` (**nothing she can do**, offer alternatives rather than a retry) · `would_break_promise` · `detour_too_long` · `position_unknown`/`route_unknown` (**a retry may work**). 🔴 **Reachability is measured, never timed** — v5 forbids a fixed limit twice, because a clock would refuse her on a run crawling five minutes from her gate and accept her on one that had passed her street. ⚠️ And an existing waiting-list **offer** now behaves the same way: it stays open after the run sets off while she is still reachable, and closes **`INELIGIBLE`** once the car has passed — "she stopped qualifying", not "the seat stopped existing". |
| 2026-10-30 | ⚠️ **The two escalating warning counters: `GET /account/warnings` and `POST /account/warnings/{warning}/dispute`.** Present them as **separate from the reliability score** — the score is the aggregate a monthly review reads, these are the sentences a member is actually told. And v5 tells us not to confuse the two counters with each other: **`LATE_BOARDING`** (she kept the car waiting and boarded — `PICKED_UP`, not a no-show) gets **2** warnings before a fee is possible; **`MISSED_COMMITMENT`** (a no-show, or a cancellation too late to refill the seat) gets **1**. 🔴 **A lateness is delivered after her drop-off and never during the trip** (v5 §10) — so it is recorded at her pickup and **does not appear in this list** until her journey ends; the message would otherwise reach a woman sitting in the car beside the people she kept waiting. The notification carries `warningId`, the **dispute link** v5 requires. ⚠️ **`feeEligible` is a flag and there is no amount** — v5 defers it to the Payments rules, so do not imply a number. Use **`meta.standing`** rather than counting the page: an overturned warning stays listed (so she can show she was cleared) and does not count. 🔒 Disputing does **not** pause the escalation — a reviewer decides — and it is once per warning. |
| 2026-10-28 | 🔁 **A switch can now move a whole recurring commitment: `switchScope` on `POST /seat-offers/{offer}/accept`.** `this_date` (**the default**) is what you have today. 🔴 **`all_future_weekdays` gives up every future morning she still holds on the old commute and returns ONE seat** — the day the offer is for. Nothing replaces the rest and nothing gives them back; each released seat goes to whoever is waiting on that day. An offer is for one occurrence, so no implementation could honestly cover a month, and v5 §231 says replacement capacity is **not guaranteed** on days she has not confirmed. **So warn clearly before sending it, and read `meta.releasedDates`** — the exact mornings it cost her, `[]` for everything else. Only **her own future** bookings are released (a morning already over is never touched; another passenger's days are untouched), and `joinOldWaitlist` is now **scoped to match**: that one date, or the whole pattern. `driver_delay` charges **nothing on any** released morning rather than turning one driver's lateness into four fees. ⚠️ **Still not built: the mixed case** — v5 leaves *"recurring switch for dates with mixed availability"* unspecified, so a per-weekday selector would be guessing. This scope is all or none. |
| 2026-10-27 | ☎️ **The Call button has something behind it: `GET /bookings/{booking}/call`.** Returns `{phone, name}` — a dialable number and the first name for the dialler screen. 🔒 **The only way to a phone number in the whole API, and an endpoint rather than a field on purpose**: a booking payload is listed, cached and proxy-logged, so a number in it would be disclosed to all of that instead of to the person who tapped Call. Every success writes a `phone_number_disclosed` line to our security log. **The gates are asymmetric, as v5 §426 specifies:** the passenger from **booking acceptance** (and a completed ride still counts — "I left my bag in your car"), the driver **only for the one passenger she is next to pick up and only after she has started**. 🔴 A driver with five confirmed bookings does **not** get five numbers: "next to pick up" is the earliest pickup she has not reached, so the icon should appear and disappear with it. Refusals are `409 CALL_NOT_AVAILABLE` with `error.fields.reason` — `booking_not_live` · `trip_not_started` · `not_next_pickup` — so you can explain instead of greying a button out; `404` for anybody who is neither party. ⚠️ **Not masked**: v5 says the call opens the device dialler, and a relay needs a telephony provider v5 defers. Hand it to the dialler — do not cache it, store it, or render it as screenshottable text. |
| 2026-10-27 | 🧹 **`cancellationRate` is removed from `GET /account/stats`.** **If you read it, stop.** It was published before anything computed it and answered `null` for every account from the day it shipped. Removed rather than computed: one rate conflates a driver calling off a morning with a passenger not turning up, which is exactly what the two Reliability scores keep apart. Use `GET /account/reliability`. |
| 2026-10-27 | ⏰ **A morning the driver never starts now has an ending.** No endpoint — a server sweep every minute (v5 §240), but it reaches you as **three new notification types** and a **new trip status**. `+1` `commute_not_started_reminder` to the driver · `+5` `commute_not_started_warning` to each passenger · `+10` a violation stamped for ops · `+20` the day becomes **`EXPIRED`** and every seat ends as `EXITED_DUE_TO_DRIVER_DELAY` (`cancelledReason: "trip_expired"`, no fee) with attendance **`DRIVER_NO_SHOW`**, plus `commute_day_expired` to each passenger. **Handle `EXPIRED` on the trip shape** — before this, a seat stayed `CONFIRMED` for ever on a morning that never happened, so a trip list claimed journeys nobody took. Each rung fires **once**. 🔴 Starting late expires nothing (v5: "if started at +12m, remains IN_PROGRESS"). ⚠️ **Do not read the +5 warning as permission to leave** — whether leaving is free is `driverDelay` on her booking, and the two become true at different moments. 🔴 And a morning **nobody had booked** costs the driver nothing: the reliability cost is per passenger left waiting, not per late day, so skipping an empty Thursday is written off with nothing on her record. |
| 2026-10-24 | 🚶‍♀️ **`POST /bookings/{booking}/exit-without-fee` — the driver never came, and leaving now costs her nothing.** She could always cancel; what it cost her was a fee, a line in the cancellation history a future driver reads, and a mark on her reliability record — **for a morning somebody else ruined**. All three move to the driver. New booking status **`EXITED_DUE_TO_DRIVER_DELAY`** (not her cancellation, not the driver's — she was *late*, which is a different failure), `cancellationFeePiastres: 0`, and the reliability event lands on the driver. She is told **with** the reason, unlike `passenger_ended_early`, because this one is about her driving. 🔒 **Entitlement is the server's finding, never a claim**: read **`driverDelay`** on `GET /bookings/{booking}` — `not_started` (departure passed, run not begun, **no grace period**), `passed_your_stop` (the car reached a stop beyond hers), or `null` meaning **do not show the button**. There is no `delayed: true`; a flag like that would be a free cancellation for the asking, paid for by a driver who was on time. Calling too early answers `409` + `error.fields.driverDelay: ["NOT_DELAYED"]`. ⚠️ v5 words the second condition as "missed agreed pickup" — nothing stores an agreed pickup **time**, only a place, so **do not write copy implying a promised pickup time exists**. 🔴 **And a fix that matters the day fees switch on:** a driver-fault cancellation used to record the configured cancellation fee against the **passenger**. It now records `0`. Harmless until today only because the fee is `0`. |
| 2026-10-24 | 🔕 **`PATCH /trips/{trip}/receive-requests`** — `Receive Requests During Ride`, per morning, default **`true`**. ⚠️ 🔴 **Nothing acts on it yet and you should not build a screen that implies otherwise**: the mid-journey seat request it governs is not built, because v5 leaves its hardest part open ("reachability depends on actual route progress and predicted ETA") and its own out-of-scope note asks for "durable states/hooks, not speculative behavior". It ships now because the default is yes — so every driver's stored answer already matches today's behaviour, and the only answer that could be broken is "no", which first collected on launch day would mean the first mid-journey request reaching a driver who had already refused. Read it back as **`receivesRequestsDuringRide`** on `GET /driver/commute-occurrences/{trip}/navigation-route`, where v5 §9 puts the toggle. Scoped to **one day**; `409` on a finished morning; `404` for a day that is not hers. 🔒 Deliberately **not** on the trip shape inside a booking — whether a driver is willing to be interrupted is hers, and no passenger screen needs it. |
| 2026-10-24 | 💬 **Chat on a seat request, before there is any seat: `GET` / `POST /seat-requests/{seatRequest}/messages`.** v5 scopes chat to the request, the booking or the waiting list, and this was the missing one — a driver weighing a request could not ask "could you be at the second gate instead?", and a passenger could not ask anything at all about the car she is about to get into. Same shapes, same refusals, same rate limit as the booking thread. 🔴 **No window**: it is open while the request is a live question (`PENDING` · `COUNTEROFFERED` · `WAITLISTED`), so read **`meta.requestStatus`** and `meta.canSend` rather than `opensAt`/`closesAt`. It **stays open through a counteroffer**, which is when it matters most, and while she is on the waiting list. The moment the request is answered it closes with `409 CHAT_NOT_OPEN` carrying the status — **the history stays readable, show it**. An approved request hands over to the booking's own thread, so keep the entry point on the request card ("no Messages tab"). ⚠️ 🔴 **Chat is not consent** — v5 §2 in terms, and it is a rule about your UI too: two people agreeing a corner in messages changes **nothing**, the meeting point moves only through a counteroffer, and a dispute is settled against that. Do not add an "agree" affordance to a message. 🔒 `POST /messages/{message}/report` now reaches a request thread as well — the thread where it matters most, since it is the one place two people talk with no relationship approved between them; it used to require a booking and would have refused her. |
| 2026-10-24 | 🕘 **Recent searches: `GET` / `DELETE /me/recent-searches`.** The chips to show on search-field focus, account-synced, with `Clear All` behind the DELETE. **Nothing creates them explicitly — running a search records it**, so there is no POST. Each entry's `criteria` is the search in the exact shape `GET /search/commutes` accepts, **properly typed** (`daysMask` is a number, not `"62"`), so a tap is "send this object straight back". Re-running the same search moves its entry to the top instead of adding one, and at most **20** are kept. 🔴 **`DELETE` clears history and nothing else**: her saved searches and her private demands survive, because those are things she deliberately made — one she named, the other makes us notify her — and a button that erased them because she wanted her search box tidy would delete work she cannot get back. 🔴 **And searching creates neither**: v5 says "search alone doesn't create a demand". 🔒 No id and no parameter on either call, and nothing reads another person's list — this is where somebody lives and works, with timestamps. It ages out by itself after **90 days**, measured from `firstSearchedAt` rather than from the last time she re-ran it. |
| 2026-10-24 | 🧬 **The two create shortcuts: `POST /commutes/{commute}/duplicate` and `/return`.** Both answer `201` with a **new draft** and leave the original untouched. 🔴 **Neither copies a passenger** — no booking, no seat request, no waiting list, no group, no generated day — and v5 asks you to say that on the screen, because a driver who assumes her riders came with her will publish the copy believing the car is full and find out on the morning. `duplicate` carries the route, the terms, the house rules and the whole weekly pattern including per-weekday times, prices and capacity; the **date window moves** (start → tomorrow when the original's has passed, her end date kept) and comes back **`null`** when the original's window is entirely spent, so check for that and open the schedule step. `return` reverses the route **properly** — ends swapped, stops in the opposite order, and each stop's **role flipped**, because a place she picks somebody up near home in the morning is where she sets her down on the way back — flips `direction`, and deliberately carries **no schedule**: a journey home leaves at a different time of day, and a prefilled `07:05` is a wrong value in the field she is least likely to re-read. Refusals are a creation's: `422 COMMUTE_VEHICLE_UNAVAILABLE` if the car has since been replaced, `404` for somebody else's. An archived commute **can** be duplicated. ⚠️ v5 proposes these under `/driver/commutes/{id}`; every other commute-management endpoint here lives under `/commutes`. |
| 2026-10-23 | 🙋‍♀️ **A waiting passenger can now say no to one seat, and "not today", without losing her place.** `POST /seat-offers/{offer}/decline` ends **that offer only** — her position, her membership and the driver's approval of her are untouched, and the next seat that frees is offered to her like anybody else's. New status `DECLINED`, separate from `CLOSED` on purpose: in her own history "I turned that Tuesday down" must not read like "that Tuesday fell through". `PATCH /seat-requests/{seatRequest}/availability` takes `{available: false}` and leaves her out of **today's** offers only; read it back as **`availableToday`** on any seat request. 🔴 **It clears itself at midnight** — the server stores the day she meant, in the commute's own timezone, so do not cache it across a day boundary and do not send a date (there is no date field, and a phone with a wrong clock would exclude her from a morning she meant to ride). Neither control costs anything: **no penalty, no reliability effect** — say so on the screen, because a woman who thinks "not today" is held against her will stop saying it. ⚠️ v5 proposes the toggle at `/waiting-list-memberships/{id}/availability`; there is no such resource — a membership **is** a waitlisted seat request, and the id you hold is that request's. Coming back available does **not** reopen offers that closed while she was out. New refusal: `409 SEAT_REQUEST_NOT_WAITLISTED`. |
| 2026-10-23 | 🔴 **Bug fix, and it was emptying cars.** When a second seat freed on a day whose first fan-out had already closed, the offer went out to **nobody** — and nothing reported a failure. Three women waiting, one seat frees, one accepts, the other two are closed `TAKEN_BY_OTHER`; a second passenger then cancels the same morning and the two who are still waiting were never told, so the car left with an empty seat. The cause was a uniqueness key on (day, request) that allowed one offer per person per day **for ever** rather than one *live* offer. Keyed on the release now. **What changes for you:** `GET /seat-offers` can legitimately show **more than one offer for the same `tripId`** on one `seatRequestId` — at most one of them `OPEN`, the rest history. Key your list by offer `id`, never by `tripId`. |
| 2026-10-23 | 📡 **The seat race is now live on the socket — and every message carries an `id` you must deduplicate on.** Section 6.2 is new: four events (`seat.opened`, `offer.accepted`, `offer.closed`, `booking.cancelled`) on two new private channels, `private-occurrence.{scheduledTripId}` for a day of a commute and `private-user.{userId}` for news that is yours alone. 🔴 **The deduplication is a requirement, not a nicety.** Each event is written into a table in the same transaction as the fact and sent by a separate pass, which is what guarantees you are never told about something that did not happen — and the price is that a crash mid-send can deliver the same event twice. Keep the last few hundred ids and drop a repeat. 🔒 The occurrence channel admits the driver, anybody holding a live booking on that day, **and anybody still waiting for a seat on it** — a woman on the waiting list has no booking at all and is exactly who "a seat opened" is for. `offer.closed` goes to her **own** channel, because putting "you did not get it" on the day's channel would tell everybody on the commute which of them lost. ⚠️ **Everything else is still inbox-only** — a new request, a counteroffer, an approval, a pickup arrival, a proposal revision, an SOS. Nothing is lost; it is simply not live yet. Keep polling `GET /notifications`. |
| 2026-10-23 | 📉 **The Reliability Score exists, so a cancellation finally costs something.** Until now a driver could cancel freely and no number moved: the stars measure the ride, not whether she turns up. `GET /account/reliability` returns **her own** standing — two separate scores, as driver and as passenger — with **every event behind it**, because v5 routes a low score to a monthly review, a suspension and a ban, and nobody should learn their score at the review. Recorded today: a driver cancelling one seat, cancelling a day, or displacing passengers by pausing / replacing her vehicle (one event per displaced passenger); a passenger's no-show, or a cancellation close to departure. A late **switch** counts exactly as a late cancellation — otherwise switching the night before was a way to dodge it. A driver-delay exit costs nobody anything. An approved appeal **reverses** an event: it stops counting and stays readable. ⚠️ **The weights are placeholders pending a product decision** — do not build a UI that implies a threshold. 🔒 No endpoint returns anybody else's, and it is not on public profiles. |
| 2026-10-23 | 🚪 **The three ends of a shared journey.** `POST /trips/{trip}/drop-off` sets **one** passenger down while the run carries on — her booking completes immediately, which is what lets her rate a ride she has finished instead of waiting for somebody else's journey to end, and her stop leaves the live route. `POST /bookings/{booking}/end-early` is the **passenger's safety exit**: no reason required, no driver confirmation, booking becomes the new **`ENDED_EARLY`** status, no fee, and her access to the car's live position ends at once along with any share link she sent. `POST /trips/{trip}/still-driving` pushes back the auto-close by 15 minutes, as often as she needs. ⚠️ A run is **only** closed automatically when nobody is aboard and nobody is still awaiting a decision — a `PENDING` attendance row blocks it, because closing over one would freeze a decision nobody made. |
| 2026-10-20 | ⭐ **Canceled Booking Feedback.** A passenger whose confirmed seat the **driver** cancelled — including by pausing the commute or replacing the vehicle — can now rate her even though no ride happened. Same endpoint; ratings carry a new **`kind`** of `completed_ride` or `canceled_booking`, and the second behaves differently in three ways: **visible immediately** (no second rating to wait for, so do not show it as pending), **editable while visible**, and **excluded from her star average** (v5 displays it distinctly and gives cancellations their own instrument). Public profiles gain a **`canceledBookingFeedback`** block beside `reviews` — keep them separate on screen. A passenger who cancelled her own seat still cannot rate anybody, and nor can the driver on a booking she cancelled: both `422 TRIP_NOT_RATEABLE`. The feedback window runs from the cancellation, not the departure. |
| 2026-10-20 | 🤝 **A published commute's times and stops can now change — with every affected passenger's yes.** Six endpoints under `change-proposals`: the driver sends one combined proposal (`departureTime` · `promisedArrivalTime` · `pickupPoints`, scoped to one morning or to that weekday from a date), each affected confirmed passenger answers `accepted` / `rejected` / `withdrawn`, and **the answer that completes unanimity applies it immediately** — there is no separate Apply step. 🔴 **No partial accept. Silence changes nothing. One refusal ends it. A revision bumps `version` and resets every answer already given** — warn before revising, and re-read before letting somebody answer. A passenger confirmed *after* the proposal went out must also approve. `all_future_on_this_weekday` clears the whole waiting list once applied (`TERMS_CHANGED` + `waitlist_cleared_by_change`), even members that still look compatible — and clears nothing if it is rejected. 🔒 A passenger is never shown how the others answered. `PUT /commutes/{commute}/route` and `/schedule` still answer `409 COMMUTE_NOT_EDITABLE` on a published commute; this is the only path. |
| 2026-10-20 | 🔒 **A day stops changing 16 hours before it departs.** Approving or accepting a pickup-point change on a day inside that window answers `409 COMMUTE_SCHEDULE_LOCKED`; approving or accepting a **seat** whose rider would land the run past the arrival the passengers on board were promised answers `409 BOOKING_BREAKS_FROZEN_PROMISE`, with the projected and promised times in `error.fields`. ⚠️ A locked day nobody has booked is not locked — the rule protects the people who planned around it. A day with no `promisedArrivalTime` is judged on capacity and detour alone. And note what did **not** change: a published commute's route and schedule were already unchangeable, so they are frozen from publish rather than 16 hours out. v5's post-lock *departure change by unanimous approval* is **not built** — it presupposes an editing capability that does not exist here, so it is a feature to build, not a restriction to add. |
| 2026-10-20 | 🤝 **The driver can counter a request's meeting point, and the passenger has to accept it in the app.** Three endpoints: `POST /driver/seat-requests/{seatRequest}/counteroffer` (either point or both, with a note), and `/seat-requests/{seatRequest}/counteroffer/accept` · `/decline` for her answer. 🔴 **Nothing moves until she accepts** — the request sits at `COUNTEROFFERED`, no booking, no seat taken, and only the end the driver actually moved is proposed. Accepting **confirms the seat** and returns the approval, but can still answer `409 SEAT_UNAVAILABLE`: the counteroffer promised a meeting place, never a free seat. Declining closes it as `COUNTEROFFER_DECLINED` — its own status, so the refusal lands on neither person's record as something they did not do. Agreed points from a counteroffer carry `source: driver_counteroffer`. 🔒 **Chat is not consent** — v5 says so in terms; never treat a message thread as the agreement. |
| 2026-10-20 | 🗺️ **The driver's map.** `GET /driver/commute-occurrences/{trip}/navigation-route` returns the ordered stops she actually drives — **2 + 2N** points: her start, each confirmed passenger's two agreed points, her end — with a routed ETA per stop and the `View Route in Google Maps` link. 🔴 **Do not assume the order is `Start → A pickup → A drop-off → B pickup → B drop-off → End`:** stops are ordered by position along her route, so shared journeys interleave; the only invariant is that each passenger's pickup precedes her own drop-off. Render `stops` as given. 🔴 **`googleMapsDirectionsUrl` can be null** when the run has more stops than one Maps link carries — use the overlapping `segments` instead; we will not hand you a link Maps would silently truncate. `GET /driver/seat-requests/{seatRequest}/route-preview` shows what accepting a pending request would do, marked `PREVIEW_NOT_CONFIRMED`, writing nothing. Both are driver-only: the payload is a list of other riders' front doors. |
| 2026-10-19 | 📍 **Every seat request now names a pickup AND a drop-off, and both are required.** `POST /commutes/{commute}/seat-requests` takes `pickup` and `dropoff`, each as either `{suggestionId}` or `{lat, lng, label}`. Neither may be omitted and neither is inferred from the driver's route any more — the drop-off previously did not exist at all and was assumed to be the end of her route. Each comes back with a `source` (`driver_suggestion` / `custom_map`); **show the difference.** A commute advertising no suggested points is still requestable — fall back to the map. Four new refusals: `SEAT_REQUEST_POINTS_SAME`, `SEAT_REQUEST_POINTS_OUT_OF_ORDER`, `SEAT_REQUEST_SUGGESTION_UNKNOWN`, and `PICKUP_DETOUR_TOO_LONG` measured for the **pair together**. Bookings now carry the agreed snapshot, so `dropoffPoint` joins `meetingPoint` — both fuzzed, and both with the label withheld, until the booking is confirmed. |
| 2026-10-19 | ⏸️ **Pausing a commute now cancels its future confirmed bookings, and so does replacing a vehicle.** 🔴 **Both reverse behaviour this file documented.** Pausing used to leave booked days untouched; replacing a car used to keep the bookings and send a `booking_vehicle_changed` notice. Neither holds: a paused commute is not running, and a replacement car is unverified, so those seats were promises we already knew we could not keep. Displaced passengers go onto a preserved waiting list with a **Previous Passenger** badge and are told once each (`commute_paused_seat_cancelled` / `vehicle_replaced_seat_cancelled`). **`booking_vehicle_changed` is gone — remove any handling for it.** Pause needs a confirmation step naming the number of seats it cancels. A run already underway is never touched. |
| 2026-10-19 | 🎟️ **On resume, the driver chooses who gets a seat** — the one exception to the automatic fan-out. Three new endpoints: `/driver/commutes/{commute}/waitlist` (removed 2026-11-29) (cards carrying `isPreviousPassenger`, `commitment`, `hasOtherConfirmedCommute`), `/driver/commutes/{commute}/waitlist/offers` (removed 2026-11-29) (`all: true` or `seatRequestIds`), and `DELETE /driver/seat-offers/{offer}` to take back an **unaccepted** offer. Her choice decides who may race, not who wins; each day is still settled by server transaction order. New notification `seats_offered_by_driver`, one per member for the whole set of days. |
| 2026-10-16 | ⏱️ **A driver`s `onTimeRate` now measures arrival as well as departure, and says how it was computed.** She counts as on time when she sets off within 10 minutes **and**, where the day carries a `promisedArrivalTime`, arrives within **5**. A day with no promise is judged on departure alone — no promise, no breach. New on a public profile`s `asDriver`: **`onTimeMetricVersion`** and **`onTimeSampleSize`**, because two drivers at "88%" under different rules are not comparable and 88% over nine runs is not the claim 88% over four hundred is. 🔴 **And a defect this fixed:** the driver rate shown to passengers was read from a column no production code ever wrote, so a real driver`s computed figure was never displayed — it sat at `null` for ever while this file said "null until computed". It is now the number we actually compute. |
| 2026-10-16 | 🔄 **Switching a seat works, on the offer you already accept.** `POST /seat-offers/{offer}/accept` takes three optional fields — `switchFromBookingId`, `switchReason` (`voluntary` or `driver_delay`) and `joinOldWaitlist`. One transaction, so there is **never** an instant with two confirmed seats and never a way to lose both; if she already holds the target day it answers `409 BOOKING_ALREADY_BOOKED` and nothing moves. `driver_delay` charges **no cancellation fee** and records the old booking as cancelled **by the driver**, so a driver running late does not land on the passenger record. `joinOldWaitlist` rejoins the old list **without that driver approving again** (she already had a seat in that car) and **reserves nothing**. A plain acceptance still sends an empty body. **Not built:** a standalone switch endpoint on the booking itself, and recurring/future-weekday scope — single date only, because a half-built recurring scope would silently release days she still wanted. |
| 2026-10-16 | 🎟️ **A freed seat is now OFFERED to everybody on the waitlist, and the first acceptance wins.** Two new endpoints: `GET /seat-offers` and `POST /seat-offers/{offer}/accept`, which returns the **booking** — no second driver approval, because everybody on the list was already approved when she waitlisted them. **So your screen 20 was right: the waitlist does now fill empty seats automatically.** It previously promoted one person into the driver inbox as a fresh decision, which could leave a seat empty for 48 hours waiting on one reply. ⚠️ **`waitlistPosition` is now an ESTIMATE** — keep showing it, never say it entitles her to the next seat; position only decides who is notified first, and number 2 can win. A loser gets `409 SEAT_OFFER_CLOSED` with `error.fields.status`: show **TAKEN_BY_OTHER** ("somebody was quicker") differently from **CLOSED** ("the seat stopped existing"). |
| 2026-10-16 | 📅 **Each weekday of a commute can now have its own departure, promised arrival, price and capacity** (Feature 03). `PUT /commutes/{commute}/schedule` takes two new optional fields — `promisedArrivalTime` and `perDay`, keyed by the day's bit. **Sending neither behaves exactly as before**, so nothing you have built changes. Each day's occurrences are generated from that day's own values and snapshot them, so a cheaper Thursday produces cheaper Thursdays while the rest of the week is untouched. Re-sending the schedule **replaces** the week rather than merging. ⚠️ A `promisedArrivalTime` is a commitment: arriving later than it counts against the driver's on-time rate outside a five-minute tolerance, so omit it rather than guessing. |
| 2026-10-16 | 🔒 **New: `boardingCode`** — a four-digit number on every booking, for the line your design draws under the car: `Plate ﺱ 4821 · PIN 7391`. It answers **"is this the right car?"**, which the passenger asks at the kerb while comparing the plate. **Both sides see the same number** (otherwise nobody could confirm it): the passenger on `GET /bookings/{booking}`, the driver there and on `GET /trips/{trip}/attendance`. One per journey, so it changes daily. 🔴 **It decides nothing** — `check-in` takes no code and never will. Attendance is the driver's tap (decision D18); the Master Plan rejected a code for that job outright, because "a PIN fails when somebody is running for the car". Do not block boarding, payment or no-show on it: a flat battery must never lock somebody out of a car she has already verified by plate and sight. It appears in no payload other passengers can read. |
| 2026-10-16 | ✅ **New: `GET /driver/verification`** — the five-item checklist the driver card is drawn from (`government_id` · `selfie` · `driving_licence` · `vehicle_registration` · `vehicle_details`), with `completed` / `of`, a per-item `status`, a **per-item `rejectionReason`** so you can say "replace only that document", and one of seven `overall` headlines matching the design's card states. Reachable **without** verification, because it is the screen that explains what is missing. `expiring` keeps the verified badge; `suspended` outranks everything. ⚠️ `completed` can read 4 while `overall` is `verified` — approval did not require a selfie then (fixed 2026-11-01, F2-2). |
| 2026-10-16 | ✅ **`PUT /account/profile/basic` now takes `firstName` + `lastName`, as the design draws it** — or `fullName`, exactly as today. Nothing breaks, so build the two-field screen whenever you like. `lastName` is optional (a single name is a real name). When you send the two fields, `publicFirstName` becomes the **given name** rather than the first token of a joined string — which is the difference between showing "عبد الرحمن" and showing "عبد". |
| 2026-10-16 | ✅ **New: `GET` / `PATCH /account/comfort-preferences`** — the comfort chips you want remembered, **per mode**, so a passenger stops re-ticking them on every search. They are **the same six values a search already accepts** (`nonsmoking` · `quiet` · `ac` · `nofood` · `luggage` · `front`), so a saved list goes straight into `requiredRules` with no translation. `chosen` tells "never answered" apart from "none of them". 🔒 **Saving a default filters nothing** — the chips are a soft `score.comfort`, never an exclusion, and a test holds it. *(An earlier draft of this entry described four fields named `smoking`/`music`/`conversation`/`airConditioning` with `yes`/`no`/`either` values. That shape was replaced before release: it invented a second vocabulary for chips the matcher already understood, and nothing read it. If you built against it, switch to `rules[]`.)* |
| 2026-10-16 | 🚗 **Vehicle replacement works, and it used to be impossible.** An approved driver could not add a vehicle at all — it answered `409 DRIVER_APPLICATION_LOCKED` — so she could not change her car without losing her approval first. Now she adds a replacement, it is reviewed on its own while her current car keeps working, and activating it moves her commutes across. 🔴 `POST /driver/vehicles/{vehicle}/activate` now **refuses an unapproved vehicle** with `422 VEHICLE_NOT_ALLOWED`, and refuses the whole swap with `422` if a live commute sells more seats than the replacement has — nothing is half-applied. Confirmed future bookings are **kept**, and each passenger gets the new `booking_vehicle_changed` notification **naming the car and plate**. |
| 2026-10-16 | ✅ **New: `GET /users/{user}/public-profile`** — another member's profile as a stranger sees it, which is what a passenger opens to check out her driver. Public handle, avatar-or-initials, join month, per-role trips/rating/on-time, and the five most recent reviews. `isVerifiedDriver` is **true only when a reviewer actually approved her**. A suspended account answers the same `404` as an id that never existed. No `area` field, and never a full name, phone, email, date of birth, gender or document. Readable by an unverified passenger on purpose — checking out your driver is the thing we most want you to do. |
| 2026-10-16 | 📌 **Three product answers now fixed, so you can build against them.** (1) **On-time tolerance is 5 minutes** — a pickup counts as on time within 5 minutes of the agreed time. The metric publishes `metricVersion` and the raw counts beside the percentage, so if the tolerance ever changes you can tell that it did. (2) **When a driver replaces her vehicle, confirmed future bookings are KEPT, not cancelled** — every affected passenger is notified, and 🔴 **the notification carries the new vehicle**, because the plate she was shown has changed and that is what she needs before standing on a kerb at 7am. (3) **Trusted contacts stay at 5**, not the 3 in the design docs — nobody loses a contact they already saved. |
| 2026-10-16 | 🟢 **Passenger identity verification is GONE. A passenger now books with a verified phone number and nothing else.** Feature 02 v3: "No passenger verification." 38 endpoints moved from the `verified` tier to `active, profile complete` — seat requests, bookings, pickup points, groups, the live trip, wait timers and the money views. **This only ever removes a 403, so nothing you have built breaks**; if you were sending people to the verification centre before letting them book, you can stop. `VERIFICATION_REQUIRED` is now returned **only** by the driver surface. 🔒 The driver side is unchanged and still needs `government_id` plus admin approval plus a verified vehicle — the person carrying strangers is checked, the person riding is vouched for by the driver who agreed to carry her. Still build screens 15 and 30: verification drives the home banner, the trust level a driver sees when deciding on a request, and her optional trust filters. |
| 2026-10-16 | 📖 **Reorganised feature by feature. No contract change — nothing you call behaves differently.** 4.1 to 4.16 are now one chapter per feature, and each stands on its own: the response shapes that used to sit together in section 5 have moved into the chapter that returns them, so you no longer read two places a few hundred lines apart to understand one call. Every chapter starts with a card naming its screens and what else it needs. `person` stays in **5** because it belongs to no single feature. **Section numbers did not change** — any link or note you have to 4.9, 6, 7 or 8 still resolves; only references to the old 5.2–5.10 were repointed to the chapters that now own those shapes. |
| 2026-10-13 | ✅ **Additive — choosing a role is now its own step, and `capabilities` tells you what an account may do.** Three new endpoints: `POST /account/initial-role`, `GET /account/onboarding-state`, `PATCH /account/preferences`. `registeredRole` on `PUT /account/profile/basic` is **now optional** — keep sending it and you still go straight to `HOME`, exactly as today; omit it and you get the new `nextStep: ROLE_SELECTION`. **Nothing you have built breaks.** New on `user`: `capabilities[]` and `initialRoleSelected` — drive the UI from `capabilities`, because `registeredRole` is now history and can legitimately disagree with it. 🔴 `ROLE_SELECTION` is returned by the profile endpoint **only**; a cold start with no role answers `BASIC_PROFILE` by design (Feature 01 §5), so re-submitting the profile is the way forward and not a loop. |
| 2026-10-13 | 🔴 **BREAKING — the local PIN is gone, and `nextStep` changed with it.** Feature 01 v3 §10 removes the PIN, biometric login and account switching from the MVP, so screens 2, 3 and 4 go too. **`nextStep` now has four values: `PHONE_OTP` · `RESTRICTED_ACCOUNT` · `BASIC_PROFILE` · `HOME`.** The old `CREATE_PIN` and `LOCAL_SECURITY_SETUP_OR_HOME` existed only to serve the PIN; `COMPLETE_PROFILE` is renamed `BASIC_PROFILE` and `ACCOUNT_SUSPENDED` is renamed `RESTRICTED_ACCOUNT` (the **error code** `ACCOUNT_SUSPENDED` is unchanged). Also gone: `pinLength` on auth responses, `hasLocalPin` on the device payload and request, and `purpose: "pin_reset"` (now `422`). `hasLocalPin` sent by a client is **ignored, not refused**, so you can remove it from the app on your own schedule. `biometricEnabled` survives as a display-only preference. |
| 2026-10-07 | **Fixed: `GET /search/commutes` 500 "Latitude out of range"** (your bug report). The seeded commutes carried a malformed route; they are repaired, and a commute whose stored route cannot be read is now **skipped** instead of failing the whole search. **A `500` no longer carries internal exception text** in `error.message` — it is the generic localised sentence. **Home `topMatches` now fills:** saving a request (`POST /commute-demands`) matches it against commutes already running, not only against ones published later (no `match_found` notice for those — the person has just seen them). Test accounts were re-seated on upcoming trips, so `nextJourney` is populated again. |
| 2026-10-06 | **Money — 2 endpoints** (the old `/driver/balance`, `GET /groups/{group}/statement`). Section 4.16. 🔴 **The fee comes out of the driver at 3% and the passenger pays the seat price** — settled, and it closes the contradiction this file carried: an 8000 seat means the passenger owes 8000 and the driver keeps 7760. On a cash trip the fee becomes a **debt the driver owes**, which eventually stops her publishing. Nothing here moves money; capture, payouts and refunds still wait on a provider. |
| 2026-10-06 | **Correction:** the new English summary said 116 endpoints against a real 124 — the header was right and the summary was not. Fixed, and a test now checks every endpoint count in the prose rather than only the one in the header, which is how the two disagreed. |
| 2026-10-06 | **This file is now entirely in English.** The Arabic summary became an English one with the same content; no section was dropped. Two stale claims fixed while translating: the summary still listed ratings as not served, and section 7 still said the profile review list and review reporting were to come — all three have been live since 2026-10-02. |
| 2026-10-06 | **Added to 2.1: the local PIN, concretely** — client-side guidance, explicitly not a contract. Store the refresh token encrypted under a key DERIVED from the PIN rather than storing the PIN or a hash of it, so there is nothing on the device to run guesses against. Plus the states usually missed: `pinLength` comes from the server, a dead refresh token must not be reported as a wrong PIN, and a reinstall deliberately starts without a PIN. Nothing was removed. |
| 2026-10-06 | **Correction:** `user.profileStatus` is `NOT_STARTED` · `BASIC_COMPLETE` — this file wrongly said `PHONE_ONLY`; the API never changed (4.2). `accountStatus` also lists `PENDING_DELETION`. The basic-profile request now lists every allowed value and the `YYYY-MM-DD` date format (4.2). |
| 2026-10-06 | **Phase 8 starts — cash is now recorded.** A cash booking's `paymentStatus` turns `PAID` about two hours after the driver confirms the passenger travelled, and `DISPUTED` when the passenger contests the record (4.7). New refusal on `POST /commutes/{commute}/publish` and `/resume`: `DRIVER_DEBT_LIMIT_REACHED` (403) when a driver owes more than the limit in platform fees from cash trips; existing rides continue. No new endpoints. |
| 2026-10-06 | **New: `/trips/{trip}/cancel` (removed 2026-11-29) — "Cancel today" (screen 23, section 4.9).** A driver calls off one day before it starts; every passenger on it is told (new notification type `trip_day_cancelled`), bookings end as `CANCELLED_BY_DRIVER`, nothing is charged. |
| 2026-10-06 | **Two product decisions.** (1) **The platform fee is deducted from the driver's price**, 3% by default and changeable by operations — screens 12 and 24 need new copy (4.7). (2) A driver may cancel a single day — `/trips/{trip}/cancel` (removed 2026-11-29). |
| 2026-10-06 | **Trip chat now refuses phone numbers and emails** (4.15): `POST /bookings/{booking}/messages` answers `422 CHAT_CONTACT_INFO_NOT_ALLOWED` and stores nothing. `containsContactInfo` stays in the shape and is always `false` for new messages. |
| 2026-10-05 | **Five more notification types** (4.14): `booking_cancelled`, `match_found` (your saved request matched), `rating_due` / `rating_due_riders` when a run completes, and one `rating_reminder` on the last day of the rating window. No endpoint changes. `autoShareTrips` is still inactive — it needs an SMS/WhatsApp provider, not the in-app inbox (4.12). |
| 2026-10-05 | **New: section 4.15 — trip chat.** Three endpoints: read a booking's conversation, send, report a message. Open from 24h before departure to 2h after the run; a blocked pair gets the same `CHAT_NOT_OPEN` as a closed window. Numbers and emails are allowed but flagged (`containsContactInfo`) — warn before acting on them. |
| 2026-10-05 | **New: section 4.14 — notifications (screen 22).** Four endpoints: the inbox with `meta.unreadCount`, mark-read, and the preference switches. Every message is already in the member's language. **Push is wired but no provider is configured yet**, so poll the inbox for now. Safety switches cannot be turned off, and a silent SOS never pushes. |
| 2026-10-05 | **Screen 35 is buildable in full.** Staff can now put an account on hold from the dashboard, and `GET /auth/me` returns `user.suspension` (`caseNumber`, `reasonCode`, `suspendedAt`, `reviewDueAt`) while it lasts; `suspensionReason` is now a ready-to-show sentence in the request's language. The `ACCOUNT_SUSPENDED` refusal carries the same four values in `error.fields`. Also: a driver on hold disappears from search until the hold is lifted. |
| 2026-10-05 | **No new endpoints — two existing fields now actually fill.** The operations dashboard can pick up an SOS and work a report, so `respondedAt` on an SOS stops being permanently `null`, and `GET /incidents/{incident}` now returns `RESOLVED`/`CLOSED` with a `resolution` the safety team wrote **to the reporter**. Read the `resolution` row in the incidents section: it is a message, not a label. |
| 2026-10-03 | 🔴 **Correction — `nextStep`.** This file listed `COMPLETE_PROFILE`, ~~VERIFY_IDENTITY~~ and ~~HOME~~; only the first is real. There are four values (`ACCOUNT_SUSPENDED`, `CREATE_PIN`, `COMPLETE_PROFILE`, `LOCAL_SECURITY_SETUP_OR_HOME`) and **verification is not one of them** — it is a per-endpoint gate, not a sign-up step. If you built a branch on VERIFY_IDENTITY or HOME, it never fires. Section 2.1 has the precedence order; a test now pins the list against the enum in both directions. |
| 2026-10-03 | **New: section 2.1 — the whole cycle, request by request.** Every call in order from sign-in to rating, both roles, with the refusals worth rendering properly and the seeded staging accounts to run it against. Nothing was removed; it sits after the build order. |
| 2026-10-02 | **Reviews and the rating filter** — 3 endpoints (`GET /commutes/{commute}/reviews`, `GET /ratings/about-me`, `POST /ratings/{rating}/report`) plus `minRating` on search. 🔒 **Reviews carry no reviewer and no exact date** — read 4.13 for why, it changes what your UI can show. A report flags for a human and takes nothing down. |
| 2026-10-02 | **Ratings** — 4 endpoints. Section 4.13. 🔴 **Double-blind:** nothing in any payload says whether the other person has rated, the rating window closes when the reveal happens, and an edit is refused the moment the rating becomes visible. Side effect you get for free: `rating` in the public summary (5.1) starts carrying numbers on search, match details, group members and the driver's request review. |
| 2026-10-02 | **Two corrections to this file, both mine.** (1) `autoShareTrips` was described as already sharing every trip. It is stored and acted on by nothing — section 4.12 now says why it needs Phase 12 and what to put on the screen meanwhile. (2) Escort mode was described as a contact watching a journey. Reading the sources, it is a **corridor night window armed by the ops team** — a dashboard control with no mobile surface and no endpoint coming. |
| 2026-10-02 | **Evidence on a report** — 2 endpoints (`POST`/`GET /incidents/{incident}/evidence`). Section 4.12. 🔴 **Images only** (video and audio are refused, with the reason given) and **nothing can be un-attached** — confirm before uploading. No path, URL or hash is ever returned, so keep your own local copy if the screen needs a thumbnail. |
| 2026-10-02 | **Share Live Trip** — 3 endpoints (`POST /trips/{trip}/live-share`, `GET /safety/live-shares`, `DELETE /safety/live-shares/{share}`) plus the public page `GET /s/{token}`, which is **not** in the OpenAPI document and is not yours to call. Section 4.12. 🔴 **`url` and `token` are returned once and are unrecoverable** — read that subsection before you write the share button. |
| 2026-09-29 | **Safety Centre** — 12 endpoints: SOS (and its cancel), trusted contacts, reports, blocking. Section 4.12. All in the **signed-in** tier: no verification gate, no complete profile. Screens 16, 26, 32 and 44 move from ⛔ to ⚠️/✅. |
| 2026-09-29 | **Route deviation** detected and reported on the trip session — `deviationDetectedAt` and `deviationDistanceMeters` on `GET /trips/{trip}` (screen 39). No new endpoint. |
| 2026-09-28 | **First version.** 92 endpoints. Phases 0–7 complete. Phase 9 (trip lifecycle) through its fourth slice: start/advance/complete, attendance with the dispute window, wait timers, live location with the Reverb channel. |
