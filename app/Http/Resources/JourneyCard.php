<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\AttendanceAnswer;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CarOnDay;
use App\Domains\Trip\Support\PlateDay;
use Illuminate\Support\Carbon;

/**
 * The parts of a journey that both home screens show, in one place.
 *
 * Screen 9 (passenger) and screen 23 (driver) are different screens with the same
 * middle: where the journey goes, when it leaves, and how many of the group have
 * said they are coming. Written once here so the two cannot drift into giving
 * different answers about the same trip.
 */
final class JourneyCard
{
    /**
     * Where the journey starts and ends, as the addresses the driver entered.
     *
     * The intermediate `pickup` stops are NOT included, and that is the point:
     * they are other passengers' meeting points, and a list of them is a list of
     * where several people stand every morning.
     *
     * @return array{originLabel: string|null, destinationLabel: string|null}
     */
    public static function route(CommuteOffer $offer): array
    {
        $origin = $offer->locations->firstWhere('type', CommuteLocationType::Origin);
        $destination = $offer->locations->firstWhere('type', CommuteLocationType::Destination);

        return [
            'originLabel' => LocalisedLabel::location($origin),
            'destinationLabel' => LocalisedLabel::location($destination),
        ];
    }

    /**
     * When it leaves, three ways.
     *
     * 🔴 `departsInMinutes` is the SERVER's countdown at the moment of the response, and
     * both screens lead with it ("departs in 51 min"). It is here because a phone with a
     * skewed clock would otherwise count down to the wrong moment, and a driver who
     * believes they have 51 minutes when they have 5 misses the run — which on a commute
     * platform is somebody late for work, not an inconvenience.
     *
     * It goes stale the second it is sent, so `departureAt` is the thing to count down
     * from; this is the offset to correct the phone's clock against.
     *
     * Negative once the departure time has passed, rather than clamped to zero: a trip
     * that is running late is a fact both screens need to be able to show.
     *
     * @return array{departureAt: string, departureLocal: string, departsInMinutes: int, isToday: bool}
     */
    public static function timing(ScheduledTrip $trip): array
    {
        return [
            'departureAt' => $trip->departure_at->toIso8601String(),
            'departureLocal' => $trip->departure_local->format('Y-m-d H:i:s'),
            'departsInMinutes' => (int) round(now()->diffInMinutes($trip->departure_at, absolute: false)),

            /*
             * Derived from the LOCAL clock of the journey, not the server's: "driving
             * today" is a statement about the day where the commute happens. Computing
             * it from a UTC date would call a 01:00 Cairo departure yesterday's run.
             */
            'isToday' => $trip->departure_local->isSameDay(
                Carbon::now($trip->commuteSchedule->timezone),
            ),
        ];
    }

    /**
     * @return array{coming: int, away: int, awaiting: int, total: int}
     */
    public static function attendance(ScheduledTrip $trip): array
    {
        if (array_key_exists('attendance_confirmed', $trip->getAttributes())) {
            $coming = (int) $trip->getAttribute('attendance_coming');
            $away = (int) $trip->getAttribute('attendance_away');
            $awaiting = max(0, (int) $trip->getAttribute('attendance_confirmed') - $coming);

            return ['coming' => $coming, 'away' => $away, 'awaiting' => $awaiting, 'total' => $coming + $away + $awaiting];
        }

        $bookings = $trip->relationLoaded('bookings') ? $trip->bookings : $trip->bookings()->get(['id', 'scheduled_trip_id', 'status', 'attendance_answer']);

        $away = $bookings->filter(fn (Booking $booking): bool => $booking->attendance_answer === AttendanceAnswer::Away)->count();
        $confirmed = $bookings->filter(fn (Booking $booking): bool => $booking->status === BookingStatus::Confirmed);
        $coming = $confirmed->filter(fn (Booking $booking): bool => $booking->attendance_answer === AttendanceAnswer::Coming)->count();
        $awaiting = $confirmed->count() - $coming;

        return [
            'coming' => $coming,
            'away' => $away,
            'awaiting' => $awaiting,
            'total' => $coming + $away + $awaiting,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function vehicle(CommuteOffer $offer, BookingStatus $status, ?ScheduledTrip $trip = null, ?string $bookingId = null): array
    {
        $car = CarOnDay::for($offer, $trip);

        return [
            'make' => $car?->make,
            'model' => $car?->model,
            'colour' => LocalisedLabel::of($car?->colour),
            'seats' => $car?->seats,
            'plateNumber' => PlateDay::shows($status, $trip, $bookingId) ? $car?->plate_number : null,
            'plateShownFrom' => $trip === null ? null : PlateDay::from($trip)->toIso8601String(),
        ];
    }
}
