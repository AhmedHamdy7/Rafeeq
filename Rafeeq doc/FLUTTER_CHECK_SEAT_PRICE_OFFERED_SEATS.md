# Flutter check: seat price when the driver offers fewer seats than the car has

## The rule (server-side, already enforced)

The seat price is calculated from the car's **approved seats** (set by the admin when the car is reviewed), never from the number of seats the driver offers on the commute.

```
share      = route km x km rate / max(approved seats, 3)
commission = max(10% x share, 8 EGP)
seat price = share + commission, rounded to the nearest 5 EGP
```

Example: the car is approved for 3 seats and the driver offers 1 seat on the commute. The price of that one seat is the same as if the driver offered 3 seats. It is never "the whole trip for one seat".

The seat price does not change when the driver changes `seatsTotal` later, on the commute or on a single day.

## What the app must do

1. The app never calculates the price. It only displays what the server returns.
2. The app never sends a price. `pricePerSeatPiastres` on create or edit is refused with 422.
3. Changing the number of offered seats in the create/edit commute screen must not change the displayed seat price.
4. All amounts are in piastres (100 piastres = 1 EGP). Divide by 100 only for display.

## Passenger reserves one seat

A passenger reserves one seat per booking, so the amount the passenger pays is the seat price: `price.totalPiastres` equals `price.seatPricePiastres`. The app must not offer a seat-count picker.

## Where the price comes from

| Screen | Endpoint | Fields |
|---|---|---|
| Driver, before publishing | `GET /api/v1/commutes/{id}/price` | `seatPricePiastres`, `driverSharePiastres`, `approvedSeats`, `tier` |
| Driver and passenger, commute/day | commute and trip resources | `seatPricePiastres` |
| Booking | `GET /api/v1/bookings/{id}` | `price.seatPricePiastres`, `price.totalPiastres` |
| Driver booking view only | same booking | `price.driverSharePiastres`, `price.driverShareTotalPiastres` |

The passenger never receives `driverSharePiastres` or `driverShareTotalPiastres`.

## Test scenario

Setup: a driver with one approved car, `approved_seats = 3`, and a route of about 50 km.

| # | Step | Expected |
|---|---|---|
| 1 | Create a commute with `seatsTotal = 3`. Open the price preview. | Note the seat price, call it P. `approvedSeats` is 3. |
| 2 | Create a second commute on the same route and car with `seatsTotal = 1`. Open the price preview. | Seat price is exactly P. |
| 3 | Publish the `seatsTotal = 1` commute. Open the generated trip day. | `seatPricePiastres` is P. `seatsTotal` is 1. |
| 4 | As a passenger, open the same trip. | Seat price is P. No driver share is shown. |
| 5 | Book the trip. A passenger reserves one seat. | `price.seatPricePiastres` is P and `price.totalPiastres` is P. |
| 6 | Edit the commute and change `seatsTotal` from 1 to 2 and back. | The displayed seat price stays P at every step. |

## Reference numbers

Standard car, 40 km, 3 approved seats: share 100 EGP, commission 10 EGP, seat price 110 EGP.

The same route with 1 offered seat is still 110 EGP, not 330 EGP.

A car approved for fewer than 3 seats is still divided by 3 (minimum divisor), so it cannot charge more per passenger.

## Failure cases to watch

- The price shown changes when the offered seats change: the app is calculating it, or reading the wrong field.
- The price is about 3 times higher with 1 offered seat: the app is showing the whole-car cost.
- The passenger sees a driver share or commission: this is a leak, report it to the backend.
- `GET /commutes/{id}/price` returns 409 `VEHICLE_SEATS_NOT_APPROVED`: the car has not been reviewed yet, so there is no price to show.

## Backend proof

The test `prices an offer of 1 seat on a 3-seat car by 3 seats, not by 1` in `tests/Feature/Commute/SeatPricingTest.php` covers this on the server.
