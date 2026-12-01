<?php

namespace App\Domains\Notification\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Notification\Events\ChatThreadEventAdded;
use App\Domains\Shared\ValueObjects\Coordinate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class ChatThreadEvents
{
    public const RequestSent = 'request_sent';

    public const WaitlistJoined = 'waitlist_joined';

    public const Counteroffered = 'counteroffered';

    public const BookingConfirmed = 'booking_confirmed';

    public const DriverArrived = 'driver_arrived';

    public const PickedUp = 'picked_up';

    public const RideCompleted = 'ride_completed';

    public const RideStarted = 'ride_started';

    public const RidersIn = 'riders_in';

    private const int SAME_STOP_METERS = 40;

    public static function forRequest(SeatRequest $request): array
    {
        return self::sorted([
            $request->isWaitlistApplication()
                ? self::item(self::WaitlistJoined, $request->created_at)
                : self::item(self::RequestSent, $request->created_at),
            self::item(self::Counteroffered, $request->counteroffered_at),
            $request->isWaitlistApplication() ? null : self::item(self::WaitlistJoined, $request->joinedWaitlistAt()),
        ]);
    }

    public static function forBooking(Booking $booking, bool $forDriver = false): array
    {
        $attendance = $booking->attendance;
        $rideEnded = in_array($booking->status, [BookingStatus::Completed, BookingStatus::EndedEarly], true);
        $rode = in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Completed, BookingStatus::EndedEarly, BookingStatus::NoShow], true);

        return self::sorted([
            self::item(self::BookingConfirmed, $booking->created_at),
            $rode ? self::item(self::RideStarted, $booking->scheduledTrip?->tripSession?->started_at) : null,
            self::item(self::DriverArrived, $attendance?->driver_arrived_notified_at),
            self::item(self::PickedUp, $attendance?->checked_in_at),
            $forDriver ? self::ridersIn($booking) : null,
            $rideEnded ? self::item(self::RideCompleted, $attendance?->checked_out_at) : null,
        ]);
    }

    public static function announce(Booking $booking, string $event, CarbonInterface $at): void
    {
        foreach ([$booking->passenger_user_id, $booking->driver_profile_id] as $recipientId) {
            ChatThreadEventAdded::dispatch($recipientId, $booking->id, self::item($event, $at));
        }
    }

    public static function announceRidersIn(Booking $booking): void
    {
        foreach (self::sameStop($booking) as $rider) {
            $item = self::ridersIn($rider);

            if ($item !== null) {
                ChatThreadEventAdded::dispatch((string) $rider->driver_profile_id, $rider->id, $item);
            }
        }
    }

    /**
     * "Mariam and Sara are in": the riders checked in at this booking's pickup, for the driver's thread.
     *
     * @return array{event: string, at: string, firstNames: list<string>}|null
     */
    private static function ridersIn(Booking $booking): ?array
    {
        if ($booking->attendance?->checked_in_at === null) {
            return null;
        }

        $riders = self::sameStop($booking)
            ->filter(fn (Booking $rider): bool => $rider->attendance?->checked_in_at !== null)
            ->sortBy(fn (Booking $rider): int => CarbonImmutable::instance($rider->attendance->checked_in_at)->getTimestamp())
            ->values();

        if ($riders->isEmpty()) {
            return null;
        }

        return [
            'event' => self::RidersIn,
            'at' => CarbonImmutable::instance($riders->last()->attendance->checked_in_at)->toIso8601String(),
            'firstNames' => $riders->map(fn (Booking $rider): string => (string) ($rider->passenger?->public_first_name ?? ''))->filter()->values()->all(),
        ];
    }

    /**
     * @return Collection<int, Booking>
     */
    private static function sameStop(Booking $booking): Collection
    {
        if ($booking->pickup_lat === null) {
            return collect([$booking]);
        }

        $here = new Coordinate((float) $booking->pickup_lat, (float) $booking->pickup_lng);

        return Booking::query()
            ->where('scheduled_trip_id', $booking->scheduled_trip_id)
            ->whereIn('status', [BookingStatus::Confirmed->value, BookingStatus::Completed->value, BookingStatus::EndedEarly->value])
            ->whereNotNull('pickup_lat')
            ->with(['attendance', 'passenger'])
            ->get()
            ->filter(fn (Booking $rider): bool => Haversine::between($here, new Coordinate((float) $rider->pickup_lat, (float) $rider->pickup_lng))->metres <= self::SAME_STOP_METERS)
            ->values();
    }

    private static function item(string $event, mixed $at): ?array
    {
        if ($at === null) {
            return null;
        }

        return ['event' => $event, 'at' => CarbonImmutable::parse($at)->toIso8601String()];
    }

    private static function sorted(array $items): array
    {
        $items = array_values(array_filter($items));

        usort($items, fn (array $a, array $b): int => CarbonImmutable::parse($a['at'])->getTimestamp() <=> CarbonImmutable::parse($b['at'])->getTimestamp());

        return $items;
    }
}
