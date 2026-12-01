# Brief: make a seat request's route impact cheap to calculate

## Your task

Find the best solution for the cost of calculating one seat request's **route impact**. Measure first, compare the
options with numbers, recommend one, and **wait for approval before changing product code**.

## Project

- Laravel 13 API, `/Users/omaraly/development/laravel/Rafeeq-Backend`, branch `feat/new-design`, at `2c497e34`.
- MySQL 8, Redis, Horizon. Tests are Pest against MySQL (container `rafeeq-test-mysql`, port 33061).
- Read `CLAUDE.md` first. No code comments. Run `vendor/bin/pint`. Never push.
- Full suite: `RAFEEQ_RATE_LIMITS=on RAFEEQ_DEV_OTP_CODE= php artisan test --parallel` (3902 passing at this commit).

## What "impact" is

For a pending seat request (a passenger asks to join a driver's day): what accepting does to that day.
`{tripId, tripDate, addedMinutes, addedMetres, maxDetourMinutes, withinLimit, tier, extraMinutes,
promisedArrivalLocal, projectedArrivalLocal, canAccept, blockReason}`. The driver decides on these figures.

## Current design

| Piece | Where |
|---|---|
| Calculation | `app/Domains/Booking/Support/RequestRouteImpact.php:25` (`for`) |
| Saved value, triggers, due time | `app/Domains/Booking/Support/StoredRouteImpact.php` (`register` :37, `queue` :58, `refresh` :107, `store` :121, `dueAt` :141) |
| Background job (unique per commute) | `app/Domains/Booking/Jobs/RefreshRouteImpacts.php` |
| One-minute sweep | `app/Console/Commands/RefreshDueRouteImpacts.php` |
| Read paths | `app/Http/Resources/DriverRequestRows.php` (`measured` :18, `savedOrMeasured` :26) |
| Driver Home | `app/Http/Resources/Home/DriverHome.php` (`pendingRequests` :475, rows cached 60 s per driver state version) |
| Columns | `database/migrations/2026_12_04_100000_store_route_impact_on_seat_requests.php` |

- `GET /driver/home` uses the saved value. If it is out of date, it **calculates on the spot** (not saved, wrapped in
  `rescue`) and answers with it.
- `GET /driver/seat-requests` and the detail calculate **every pending row live** on every call.
- Any change (request, the day's riders, times or status, the commute's stops) marks **all pending requests of that
  commute** unmeasured at once and queues the job.

## Call chain of one calculation

1. `BuildNavigationItineraryAction::preview` (`app/Domains/Trip/Actions/BuildNavigationItineraryAction.php:117`):
   the day's route **with** this rider.
2. `BuildNavigationItineraryAction::current` (:156): the route **without** her. Both call `driverEndpoints` (:253)
   and `confirmedPassengerPoints` (:295, a `bookings` query each time).
3. Each goes through `NavigationItinerary::compose` (`app/Domains/Trip/Support/NavigationItinerary.php:61`):
   `StopOrder::along` (a start → end "spine" lookup when there are passenger points), then **one `routeBetween` per
   leg** (:104). The class explains why legs: real ETAs per stop, no invented split of a total.
4. `PickupDetour::measureAll` (`app/Domains/Booking/Support/PickupDetour.php:74`): `inRoadOrder` spine (:242), the
   route with her two points (:86), the baseline (:88), and `runTotalFor` (:122), which asks origin → destination
   again (:126) and sums approved custom pickups (:183).
5. `ApproveSeatRequestAction::frozenBlockReason`
   (`app/Domains/Booking/Actions/ApproveSeatRequestAction.php:321`): for each **locked** candidate day, builds
   itineraries again.
6. Every `routeBetween` goes through `CachingGeoEngine` (`app/Domains/Geo/Support/CachingGeoEngine.php:47`): a
   `route_cache` select, then on a hit an `UPDATE hit_count` (:56), on a miss a provider call and an insert. There is
   no in-memory reuse within one request.

## Measurements

Scenario: the seed in `tests/Feature/Card/AggregateBudgetTest.php`: one driver, 4 trips, 30 requests (5 pending),
25 confirmed bookings **without pickup coordinates** (so every day behaves like an empty car). Straight-line geo
engine. No day inside the schedule lock. Queries counted with `Tests\Support\QueryBudget`. **Latency and the real
provider were not measured.**

| `GET /driver/home` | Queries, cold | Cached |
|---|---|---|
| Before the request card carried these fields | 33 | 11 |
| All 5 calculated live on the read | 166 (about 94 on `route_cache`: 49 selects, 41 hit updates, 4 inserts) | 11 |
| All 5 saved (current normal case) | 42, no routing | 11 |

**One unready request: 23 extra queries** (net).

| Queries | Source |
|---|---|
| 9 | `route_cache` selects |
| 9 | `route_cache` hit-count updates |
| 2 | `bookings` for the day (preview and current) |
| 1 each | `commute_offers`, `commute_locations`, `scheduled_trips`, sum of approved pickup minutes |

### Reproduce

Append to `AggregateBudgetTest.php`, run with `--filter='zz profiles'`, then revert:

```php
it('zz profiles one unready request', function () {
    $run = function (): array {
        Illuminate\Support\Facades\Cache::flush();
        $by = [];

        foreach (QueryBudget::aggregateQueries(QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/home')->assertOk())) as $q) {
            $key = substr(preg_replace('/\?(, \?)*/', '?', $q['sql']), 0, 120);
            $by[$key] = ($by[$key] ?? 0) + 1;
        }

        return $by;
    };

    $saved = $run->call($this);
    $first = SeatRequest::query()->where('status', 'pending')->whereIn('commute_offer_id', $this->commuteIds)->orderBy('created_at')->orderBy('id')->first();
    SeatRequest::query()->whereKey($first->id)->toBase()->update(['route_impact_due_at' => null]);
    $unready = $run->call($this);

    foreach ($unready as $key => $count) {
        if (($extra = $count - ($saved[$key] ?? 0)) !== 0) {
            fwrite(STDERR, $extra.'  '.$key."\n");
        }
    }

    expect(true)->toBeTrue();
});
```

## Read from the code, not measured (verify these)

- On an empty car the 9 lookups cover about **5 distinct routes**: three legs of the preview, the route with her two
  points, and origin → destination, which is asked about 5 times (preview spine, current leg, `inRoadOrder`,
  baseline, `runTotalFor`).
- Each booked rider with agreed points adds 2 stops to both itineraries: about 4 more lookups (8 queries), plus one
  spine lookup for the first rider. Three riders would give roughly 50 queries per request.
- A day inside the schedule lock adds more through `frozenBlockReason`; recurring requests check several days.
- The requests list pays the full cost for every pending row on every page load, and the job pays it for every pending
  request of a commute on every change.
- Rows of one day share the "current" itinerary, the endpoints and the confirmed points, but each row rebuilds them.

## Rules a solution must keep

- Query budget: aggregates at most **12** queries (the test measures with caches warm); p95 **250 ms**.
- Geo only behind `GeoQueryEngine`. No provider call per list row in an aggregate is the stated rule; today's live
  fallback bends it.
- **Never** a routing call inside the seat-allocation transaction or its row locks. Avoid updating other requests'
  rows inside it (deadlock risk).
- Strict Eloquent: no lazy loading, no missing attributes. `rescue` on Home would hide such an error as a `null`
  impact, so assert figures are present in tests.
- Same output: identical `impact` and `fit` values as today.
- Owner decisions: **no "calculating" state**; Home answers with figures ready; never show an out-of-date figure;
  a routing failure must not fail Home. A route that can't be measured sends `null` figures.
- Correct when the queue worker is down.
- A-04: an undone action produces no push or `card.updated` (`tests/Feature/Card/UndoTest.php`).

## Directions to evaluate (not ranked, not exhaustive)

1. Remember routes in memory for the length of one request or job.
2. Defer, batch or drop the `hit_count` update.
3. Load several `route_cache` rows in one query.
4. Build the day's shared data once per day instead of once per request.
5. Remove repeated questions between itinerary, detour and lock checks.
6. Calculate at write time for the new request, keeping the background job for the rest.
7. Narrow what a change invalidates (one day, not the whole commute).
8. A different storage or cache shape for route lookups (for example Redis).

## Tests that protect the behaviour

`tests/Feature/Booking/StoredRouteImpactTest.php`, `DriverRequestsGapsTest.php`, `RequestFitTest.php`,
`tests/Feature/Trip/NavigationRouteTest.php`, `tests/Feature/Card/AggregateBudgetTest.php`, `UndoTest.php`,
`tests/Feature/Http/HomeScreenTest.php`.

## Deliverable

1. Your own measurements: queries and time for 1 and 5 requests, with 0 and 3 booked riders, saved, unready and
   provider-miss.
2. The options with expected savings, risk and size.
3. One recommendation and why.
4. Anything above that you found to be wrong.
