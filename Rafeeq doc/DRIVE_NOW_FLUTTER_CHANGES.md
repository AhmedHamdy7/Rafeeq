# A trip whenever the driver wants — what the Flutter app must change

Backend, 2026-12-02. No endpoint or field was added or removed. Only the times changed.

## 1. Creating a trip
- A driver can publish a trip for today, even one leaving in a few minutes. Its first trip is today.
- Do not block a start date of today or a time soon after now in the create-trip form.
- `firstTripSkipped` (on a trip) and `tooSoon` (trips riders need) are now always `null`.
  - Remove any "too soon, starts next week" text.
  - Show `firstTrips` as it comes.

## 2. Riders asking for a seat
- A rider can find a trip and ask for a seat until its departure time.
  - Before, requests closed 30 minutes before her pickup.
- After her pickup time she gets `422 REQUEST_TOO_LATE`.
- After the trip's departure she gets `422 BOOKING_DEADLINE_PASSED`.
  - Text: "This trip has already left."
- `answerBy` can now be as late as her pickup time.

## 3. Starting the drive
- **Start drive** opens at the departure time, not 90 minutes before it.
  - Use `nextRun.canStart` and `nextRun.startOpensAt` from Driver Home.
  - `startOpensAt` now equals the departure time.
  - Before it, `POST /trips/{trip}/start` answers `422 TRIP_TOO_EARLY_TO_START`.
  - Text: "You can start at 18:00."
- After the departure time the driver can start whenever he wants.
  - Example: a trip at 18:00 with nobody booked. He waits for requests and starts at 18:20.
  - Keep **Start drive** visible and enabled while `canStart` is true.
- If nobody booked:
  - No "you're late" reminder, no lateness mark, and the trip is not expired that day.
  - `nextRun.startDeadlines` is `null`. Hide the late and expiry countdown.
  - The trip closes on its own only after its date has passed.
- If a rider is booked, nothing changes: the reminder, the warning to riders, the lateness mark and the expiry
  20 minutes after departure all stay as today.
- Return trips work the same way.
