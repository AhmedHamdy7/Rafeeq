# Backend changes for the app (2026-11-30)

**Branch:** backend `feat/new-design`, commits `f398e415` → `2c497e34`. Not pushed and not on staging, so test
against the local backend.
**Full field reference:** `docs/api/mobile-api-guide.md` in the app repo (updated copy).

## 0. Before testing locally

The local database does not have the new migration yet. In the backend repo:

```bash
php artisan migrate
```

Then restart the local backend (`tool/local_backend/stop.sh`, `start.sh`) so Horizon loads the new code. Without the
migration, creating or changing a seat request fails.

## 1. `GET /home` → `nextJourney`

**Fixed:** no more empty `{}` values and no `"0"` key.

**New:** `nextJourney.card`, identical to `upNext.homeCard.card` when that card is this ride.

**Now absent** (not `null`, not `{}`) when they don't apply:
`returnOptions`, `alsoOnLinked`, `linkedBooking`, `passenger`, `price.driverSharePiastres`,
`price.driverShareTotalPiastres`, `cancelledNote`, `keepRiding`, `myRating`, `rateBy`, `warning`.
Model every one of them as nullable and optional.

```json
"card": { "tag": "BOOKED", "reason": "booked", "steps": ["requested", "booked", "ride_day", "done"],
          "stepIndex": 1, "stepLabel": null, "priority": 30, "updatedAt": "2026-09-26T05:00:00+00:00" }
```

## 2. One booking card everywhere

Her card is now the same on `GET /home`, `GET /bookings/{booking}` and Activity (`target.card`). Handle every reason
on all three screens:

| Situation | `reason` |
|---|---|
| Booked, a later day | `booked` |
| Booked, today | `today` |
| Driver on the way | `driver_on_the_way` |
| Driver waiting at the stop | `driver_waiting` |
| On board | `on_board` |
| Driver late, or she left because of the delay | `driver_running_late` |
| Trip is pausing | `trip_pausing` |
| Ride finished | `arrived` |
| Cancelled by her | `cancelled_by_you` |
| Cancelled by the driver, or the day expired | `driver_cancelled` |
| Trip deleted | `trip_deleted` |
| Seat given to another rider | `seat_swapped_out` |
| No-show | `missed` |
| No-show with her dispute open | `checking_dispute` |

`upNext.homeCard.card.updatedAt` is now filled for a booking.

## 3. Recent searches

In `GET /me/recent-searches` and `GET /home` → `recentSearches[]`, these `criteria` keys are absent when unused:
`minSeatsOpen`, `dates`, `audiencePreference`, `womenOnly`, `minRating`, `rules`.

## 4. Driver Home: the full request card (H7, step M1-5)

`pendingRequests.items[]` and `upNext.homeCard.request` (when `homeCard.kind` is `seat_request`) are now the same
rows as `GET /driver/seat-requests`. No second call is needed.

New on these rows:

| Field | Content |
|---|---|
| `tripDate`, `departureLocal`, `originLabel`, `destinationLabel` | The day and route asked for |
| `rider` | `{firstName, rating, rides, onTimeRate, photoUrl}` |
| `fit` | `{level, pickupIsYourStop, stopLabel, addedMinutes, arrivesOnTime, projectedArrivalLocal, lateMinutes, leg, dropoffLabel, stillLeaveAtLocal}` |
| `days[]` | `{date, state}`; `state`: `seat` · `last_seat` · `full` |
| `suggestedStop` | `{stopId, label, walkMinutes, addedMinutes}` or `null` |
| `impact` | `{tripId, tripDate, addedMinutes, addedMetres, maxDetourMinutes, withinLimit, tier, extraMinutes, promisedArrivalLocal, projectedArrivalLocal, canAccept, blockReason}` or `null` |
| `commuteStatus`, `commuteIntake`, `commuteOperation`, `commuteOperationReason` | Trip state |
| `hasOtherConfirmedCommute` | boolean |

`fit.projectedArrivalLocal` is `HH:MM`. `impact.projectedArrivalLocal` is `YYYY-MM-DD HH:MM:SS`.

### 🔴 When `impact` is `null`

It happens on a decided request, or when the route can't be measured. This applies to the Home card, the requests
list and the request detail.

| Field | Value |
|---|---|
| `fit.arrivesOnTime` | `null` |
| `fit.lateMinutes` | `null` |
| `fit.projectedArrivalLocal` | `null` |
| `fit.addedMinutes` | `null` when `level` is `costs`; `0` when `fits` |

- **Hide** the arrival and added minutes. Never default them (`?? 0`, `?? true`).
- A missing `canAccept` does not mean blocked. The server checks again on accept.
- There is **no "calculating" state**: figures arrive ready in the response.

```dart
factory DriverRequestFitModel.fromJson(Map<String, dynamic> json) =>
    DriverRequestFitModel(
      level: json['level'] as String?,
      addedMinutes: (json['addedMinutes'] as num?)?.toInt(),
      arrivesOnTime: json['arrivesOnTime'] as bool?,
      lateMinutes: (json['lateMinutes'] as num?)?.toInt(),
      projectedArrivalLocal: json['projectedArrivalLocal'] as String?,
    );
```

**Refresh:** on `card.updated` with `kind: seat_request` (channel `private-user.{userId}`), refetch `/driver/home`
with its ETag.

**Existing code:** `driver_requests_list.dart` and `driver_request_labels.dart` use `addedMinutes ?? 0`. Remove those
defaults when the screen is rebuilt (M3).

## 5. New: `GET /driver/onboarding-summary` (D1.1, step M3)

"Each seat EGP 85 · you keep EGP 68", before any trip exists. Any signed-in, active account; no driver application
needed.

```json
{ "success": true, "data": { "typicalSeatPiastres": 7000, "keepPiastres": 5600 } }
```

- `data` is **`null`** when Home or Work is not saved, or they are within 200 m: hide the line.
- Priced for the saved Home → Work. Until a car's seats are approved it assumes a Standard car over 3 seats, so the
  figure can change after review.
- `401` without a token, `403` for a suspended account.

## 6. Commission wording

The fee is **taken out of** the seat price: `max(round(rate × seat), minimum)` (20%, at least EGP 8), and the driver
keeps `seat − fee`. The passenger pays the seat price only. The guide said otherwise in places; it is corrected.

## 7. Known server bugs (not fixed yet)

In `GET /home` → `upNext.homeCard.title` for a **booking** card:

| Field | Problem | Use instead |
|---|---|---|
| `driverFirstName` | Always `null` | `nextJourney.driver.publicFirstName` |
| `pickupLocal` | Shows minutes:seconds (`12:00` for 07:12) | `nextJourney.pickup.local` |

Request and seat-offer cards are not affected. The workaround applies when `homeCard.id` equals `nextJourney.id`.

## Checklist

- [ ] `nextJourney`: optional fields nullable; parse `card`.
- [ ] Booking card: all reasons on Home, booking detail and Activity.
- [ ] Recent searches: optional criteria keys.
- [ ] Driver request card: `fit` model with nullable figures; hide them when `impact` is `null`.
- [ ] Refetch Driver Home on `card.updated`.
- [ ] Onboarding summary line, hidden on `data: null`.
- [ ] Close the three backend items in `TODO.md` (`/home` bug, onboarding summary, guide vs code).
