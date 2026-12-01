<?php

namespace App\Domains\Payment\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\PaymentStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Trip\Enums\WarningFeeStatus;
use App\Domains\Trip\Models\MemberWarning;
use App\Http\Resources\JourneyCard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class PassengerMonth
{
    public static function owedRidesPiastres(string $userId): int
    {
        return (int) UnpaidRide::query()
            ->where('passenger_user_id', $userId)
            ->where('status', UnpaidRideStatus::Open->value)
            ->sum('amount_piastres');
    }

    /**
     * @return array{bookingId: string, date: string}|null
     */
    public static function owedOn(string $userId): ?array
    {
        $booking = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->where('bookings.passenger_user_id', $userId)
            ->where('bookings.status', BookingStatus::Confirmed->value)
            ->where('bookings.payment_status', PaymentStatus::NotDue->value)
            ->where(fn ($query) => $query->where('bookings.fee_line_piastres', '>', 0)->orWhere('bookings.owed_rides_piastres', '>', 0))
            ->where('scheduled_trips.status', ScheduledTripStatus::Scheduled->value)
            ->where('scheduled_trips.departure_at', '>', now())
            ->orderBy('scheduled_trips.departure_at')
            ->first(['bookings.id', 'scheduled_trips.trip_date']);

        return $booking === null ? null : [
            'bookingId' => (string) $booking->id,
            'date' => CarbonImmutable::parse($booking->trip_date)->toDateString(),
        ];
    }

    /**
     * @return list<array{date: string, bookingId: string|null, driverFirstName: string|null, kind: string, commitment: string|null, routeLabel: string|null, amountPiastres: int, status: string, disputeBy: string|null, unpaidRideId: string|null, settleDate: string|null}>
     */
    public static function items(string $userId, DebtStanding $standing, ?CarbonImmutable $month = null): array
    {
        $month = ($month ?? CarbonImmutable::now(SettlementWeek::TIMEZONE))->startOfMonth();
        $from = $month->toDateString();
        $to = $month->endOfMonth()->toDateString();

        $unpaid = UnpaidRide::query()
            ->where('passenger_user_id', $userId)
            ->whereIn('booking_id', Booking::query()
                ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
                ->where('bookings.passenger_user_id', $userId)
                ->whereBetween('scheduled_trips.trip_date', [$from, $to])
                ->select('bookings.id'))
            ->with('settleBooking.scheduledTrip')
            ->get();

        $rides = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->where('bookings.passenger_user_id', $userId)
            ->where('bookings.payment_status', PaymentStatus::Paid->value)
            ->whereBetween('scheduled_trips.trip_date', [$from, $to])
            ->select('bookings.*')
            ->get();

        $warnings = MemberWarning::query()
            ->where('user_id', $userId)
            ->where('fee_piastres', '>', 0)
            ->whereIn('fee_status', [WarningFeeStatus::Pending->value, WarningFeeStatus::Charged->value, WarningFeeStatus::Waived->value, WarningFeeStatus::Reversed->value])
            ->whereBetween('occurred_on', [$from, $to])
            ->get();

        $bookingIds = $rides->pluck('id')
            ->merge($unpaid->pluck('booking_id'))
            ->merge($warnings->pluck('booking_id'))
            ->filter()
            ->unique()
            ->values();

        $bookings = Booking::query()
            ->whereIn('id', $bookingIds)
            ->with(['scheduledTrip.commuteOffer.locations', 'seatRequest'])
            ->get()
            ->keyBy('id');

        $drivers = User::query()
            ->whereIn('id', $bookings->pluck('driver_profile_id')->filter()->unique()->values())
            ->pluck('public_first_name', 'id');

        $entryTimes = DebtEntry::query()
            ->whereIn('id', $warnings->pluck('debt_entry_id')->filter()->values())
            ->pluck('created_at', 'id');

        $items = [];
        $reported = $unpaid->filter(fn (UnpaidRide $ride): bool => $ride->status !== UnpaidRideStatus::Overturned)->pluck('booking_id')->all();

        foreach ($rides as $ride) {
            if (in_array($ride->id, $reported, true)) {
                continue;
            }

            $items[] = self::row($bookings->get($ride->id), $drivers, 'ride', (int) $ride->price_snapshot_piastres, 'paid_cash', null);
        }

        foreach ($unpaid as $ride) {
            $disputeBy = $ride->status === UnpaidRideStatus::Open && $ride->disputed_at === null
                ? ($ride->settleBooking?->scheduledTrip?->departure_at ?? $ride->settle_by)
                : null;

            $status = match ($ride->status) {
                UnpaidRideStatus::Collected => 'paid_cash',
                UnpaidRideStatus::Overturned => 'dropped',
                UnpaidRideStatus::OnHold => 'on_hold',
                UnpaidRideStatus::MovedToDebt => 'added_to_next',
                UnpaidRideStatus::Open => $disputeBy !== null && $disputeBy->isFuture() ? 'disputable' : 'added_to_next',
            };

            $row = self::row($bookings->get($ride->booking_id), $drivers, 'unpaid_ride', (int) $ride->amount_piastres, $status, $status === 'disputable' ? $disputeBy : null);
            $row['unpaidRideId'] = (string) $ride->getKey();
            $row['settleDate'] = self::settleDate($ride);
            $items[] = $row;
        }

        foreach ($warnings as $warning) {
            $disputeBy = $warning->delivered_at?->copy()->addHours(FeeSettings::appealHours());
            $chargedAt = $warning->debt_entry_id === null ? null : ($entryTimes[$warning->debt_entry_id] ?? null);

            $status = match (true) {
                in_array($warning->fee_status, [WarningFeeStatus::Waived, WarningFeeStatus::Reversed], true) => 'dropped',
                $warning->disputed_at !== null && $warning->dispute_resolution === null => 'on_hold',
                $warning->disputed_at === null && $disputeBy !== null && $disputeBy->isFuture() => 'disputable',
                $chargedAt !== null && self::collected($standing, CarbonImmutable::parse($chargedAt)) => 'paid_cash',
                default => 'added_to_next',
            };

            $booking = $warning->booking_id === null ? null : $bookings->get($warning->booking_id);
            $row = self::row($booking, $drivers, $warning->kind->value, (int) $warning->fee_piastres, $status, $status === 'disputable' ? $disputeBy : null);
            $row['date'] = $warning->occurred_on->toDateString();
            $items[] = $row;
        }

        usort($items, fn (array $a, array $b): int => [$b['date'], $b['kind']] <=> [$a['date'], $a['kind']]);

        return $items;
    }

    private static function collected(DebtStanding $standing, CarbonImmutable $chargedAt): bool
    {
        return $standing->owedPiastres() === 0
            || ($standing->oldestUnpaidAt !== null && $standing->oldestUnpaidAt->gt($chargedAt));
    }

    /**
     * @param  Collection<string, string|null>  $drivers
     * @return array{date: string, bookingId: string|null, driverFirstName: string|null, kind: string, commitment: string|null, routeLabel: string|null, amountPiastres: int, status: string, disputeBy: string|null, unpaidRideId: string|null, settleDate: string|null}
     */
    private static function row(?Booking $booking, Collection $drivers, string $kind, int $amount, string $status, ?\DateTimeInterface $disputeBy): array
    {
        $trip = $booking?->scheduledTrip;
        $route = $trip?->commuteOffer === null ? null : JourneyCard::route($trip->commuteOffer);

        return [
            'date' => $trip?->trip_date?->toDateString() ?? CarbonImmutable::now(SettlementWeek::TIMEZONE)->toDateString(),
            'bookingId' => $booking?->id,
            'driverFirstName' => $booking === null ? null : ($drivers[$booking->driver_profile_id] ?? null),
            'kind' => $kind,
            'commitment' => $booking?->seatRequest?->commitment?->value,
            'routeLabel' => $route === null ? null : (implode(' → ', array_filter([$route['originLabel'] ?? null, $route['destinationLabel'] ?? null])) ?: null),
            'amountPiastres' => $amount,
            'status' => $status,
            'disputeBy' => $disputeBy === null ? null : CarbonImmutable::instance($disputeBy)->utc()->toIso8601String(),
            'unpaidRideId' => null,
            'settleDate' => null,
        ];
    }

    public static function settleDate(UnpaidRide $ride): ?string
    {
        $date = $ride->settleBooking?->scheduledTrip?->trip_date?->toDateString();

        return $date ?? ($ride->settle_by === null ? null : CarbonImmutable::instance($ride->settle_by)->setTimezone(SettlementWeek::TIMEZONE)->toDateString());
    }
}
