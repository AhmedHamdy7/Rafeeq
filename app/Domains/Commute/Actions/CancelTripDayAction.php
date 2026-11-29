<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Enums\BookingActorType;
use App\Domains\Booking\Enums\BookingEventType;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\BookingEventLog;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Enums\TripCancelledBy;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Outbox\Effects\ChargeDriverFeeEffect;
use App\Domains\Outbox\Effects\RecordReliabilityEventEffect;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Payment\Support\FeeLines;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Reliability\Enums\ReliabilityEventCause;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * "Cancel today" (screen 23): the driver calls off ONE day and the rest of the commute stands
 * (Screen Map §8.6, decided 2026-10-06).
 *
 * Until this existed the only tools were pausing or archiving the whole commute — so a driver who
 * was ill on a Tuesday either drove anyway or quietly did not turn up, and the second is the worst
 * thing that can happen to somebody waiting at a gate at seven in the morning.
 *
 * Everything on that day ends together, under the trip's lock:
 *
 * - every live booking becomes `cancelled_by_driver`, with a booking event naming the driver as
 *   the actor — the record a future reliability measure will count;
 * - seats go back to zero, and nobody is promoted from the waitlist (there is no run to promote
 *   them onto);
 * - a pending one-day request for that date is expired rather than left for the driver to answer;
 * - every passenger is told, by name and date — and NOT the reason, which may be personal and
 *   would show on a lock screen.
 *
 * 🔴 Money: the passengers pay nothing; the driver pays the driver-cancel fee by the notice he gave,
 * per confirmed seat (PAY-23; Feature 03 backend file C-6) — previewed first by
 * `GET /trips/{trip}/cancel-preview` (C-9). Nothing is refunded because nothing was paid: every
 * booking is cash, settled on the day.
 *
 * Only a day that has not started. Once the run is under way, ending it is the trip lifecycle's
 * job (`AdvanceTripAction`), with its own record of what happened on the road.
 */
final readonly class CancelTripDayAction
{
    public function execute(ScheduledTrip $trip, User $driver, ?string $reason = null): ScheduledTrip
    {
        return $this->cancel($trip, $driver, $reason ?? 'driver_cancelled_day');
    }

    public function byPlatform(ScheduledTrip $trip, string $reason): ScheduledTrip
    {
        return $this->cancel($trip, null, $reason);
    }

    private function cancel(ScheduledTrip $trip, ?User $driver, string $reason): ScheduledTrip
    {
        return DB::transaction(fn () => CardChanges::batch(function () use ($trip, $driver, $reason): ScheduledTrip {
            $trip = ScheduledTrip::query()->whereKey($trip->id)->with('commuteOffer')->lockForUpdate()->firstOrFail();

            if ($trip->status !== ScheduledTripStatus::Scheduled) {
                throw DomainException::of(ErrorCode::TripNotCancellable, fields: [
                    'status' => [strtoupper($trip->status->value)],
                ]);
            }

            $trip->forceFill([
                'status' => ScheduledTripStatus::Cancelled->value,
                'cancelled_reason' => $reason,
                'cancelled_by' => $driver === null ? TripCancelledBy::Platform->value : TripCancelledBy::Driver->value,
                'seats_taken' => 0,
            ])->save();

            SeatOfferClosure::closeOnTrips([(string) $trip->getKey()], SeatOfferClosedReason::DayCancelled);

            $bookings = Booking::query()
                ->where('scheduled_trip_id', $trip->id)
                ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Confirmed->value])
                ->with('passenger')
                ->lockForUpdate()
                ->get();

            foreach ($bookings as $booking) {
                $from = $booking->status;
                $wasConfirmed = $from === BookingStatus::Confirmed;

                $booking->forceFill([
                    'status' => BookingStatus::CancelledByDriver->value,
                    'cancelled_at' => now(),
                    'cancelled_reason' => $driver === null ? 'platform_cancelled_day' : 'driver_cancelled_day',
                    'cancel_code' => $driver === null ? CancelCode::CancelledByPlatform->value : CancelCode::DayCancelled->value,
                    'cancellation_fee_piastres' => 0,
                ])->save();

                FeeLines::refresh($booking->passenger_user_id);

                if ((int) $booking->owed_rides_piastres > 0) {
                    OwedRides::refresh((string) $booking->passenger_user_id, (string) $booking->driver_profile_id);
                }

                BookingEventLog::record(
                    $booking,
                    BookingEventType::Cancelled,
                    $driver === null ? BookingActorType::System : BookingActorType::Driver,
                    $driver?->id,
                    from: $from,
                    metadata: ['trip_cancelled' => true, 'seats_released' => $booking->seats_reserved],
                );

                /*
                 * 🔴 Per passenger, on her driver record (Feature 03 v5: a cancellation reduces the
                 * Reliability Score even when the fee is paid).
                 *
                 * Per passenger rather than once for the day, because the harm is per person: five
                 * women rearranging their mornings is five times the harm of one, and a flat charge
                 * would make calling off a full car cost exactly what calling off an empty one
                 * does. The weight for a day is lower than for singling out one booking —
                 * cancelling the whole morning is at least not a decision about a particular woman.
                 */
                // PAY-23 (C-6): the driver-cancel fee by the notice he gave, per confirmed seat.
                if ($driver === null) {
                    if ($booking->passenger !== null) {
                        Notifier::send($booking->passenger, NotificationType::TripDayCancelledByPlatform, [
                            'date' => $trip->trip_date->format('j/n'),
                            'time' => $trip->departure_local?->format('H:i') ?? '',
                        ], ['tripId' => $trip->id, 'bookingId' => $booking->id], dedupeKey: "trip_day_cancelled_by_platform:{$booking->id}");
                    }

                    continue;
                }

                if ($wasConfirmed) {
                    ChargeDriverFeeEffect::later($booking, DriverFees::CANCEL, DriverFees::cancelPercent($trip->departure_at), 'PAY-23');
                }

                RecordReliabilityEventEffect::later(
                    (string) $trip->commuteOffer->driver_profile_id,
                    ReliabilityEventKind::DriverCancelledDay,
                    "driver_cancelled_day:{$booking->getKey()}",
                    booking: $booking,
                    scheduledTripId: (string) $trip->id,
                    commuteOfferId: (string) $trip->commute_offer_id,
                    cause: ReliabilityEventCause::CancelledDay,
                    groupId: (string) $trip->id,
                );

                if ($booking->passenger !== null) {
                    Notifier::send($booking->passenger, NotificationType::TripDayCancelled, [
                        'name' => $driver->public_first_name,
                        'date' => $trip->trip_date->format('j/n'),
                    ], ['tripId' => $trip->id, 'bookingId' => $booking->id], dedupeKey: "trip_day_cancelled:{$booking->getKey()}");
                }
            }

            // A one-day request for this date can no longer be answered with a seat.
            SeatRequest::query()
                ->where('scheduled_trip_id', $trip->id)
                ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Waitlisted->value])
                ->update(['status' => SeatRequestStatus::Expired->value]);

            $changes = CardChanges::of((string) $trip->commuteOffer->driver_profile_id, CardKind::Drive, (string) $trip->getKey());

            foreach ($bookings as $booking) {
                $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey());
            }

            $changes->flush();

            return $trip;
        }));
    }
}
