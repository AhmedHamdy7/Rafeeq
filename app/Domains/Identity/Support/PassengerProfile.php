<?php

namespace App\Domains\Identity\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Payment\Actions\ChargePendingFeesAction;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtStanding;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Payment\Support\PassengerFees;
use App\Domains\Shared\Support\ReadConnection;
use App\Domains\Trip\Enums\DisputeResolution;
use App\Domains\Trip\Enums\WarningFeeStatus;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\MemberWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PassengerProfile
{
    public const int WINDOW_DAYS = 90;

    public const int RECENT = 10;

    public const int LADDER_STEPS = 5;

    /**
     * @return array{completedTripsAsPassenger: int, completedTripsAsDriver: int, ratingAsPassenger: float|null, ratingAsDriver: float|null, noShowCount: int, computedAt: string|null, ridesCount: int, rating: float|null, onTimeRate: float|null, ridingSince: string|null, areaLabel: string|null, warningsCount: int, ratingsCount: int, owedPiastres: int, watchingCount: int, photo: array{state: string, rejectionReason: string|null, url: string|null}|null}
     */
    public static function summary(User $user, ?UserStat $stats): array
    {
        $row = DB::connection(ReadConnection::NAME)->selectOne(
            'select (select min(scheduled_trips.trip_date) from bookings join scheduled_trips on scheduled_trips.id = bookings.scheduled_trip_id where bookings.passenger_user_id = ? and bookings.status = ?) as riding_since, '
            .'(select area_label from user_places where user_id = ? and kind = ? limit 1) as area_label, '
            .'(select count(*) from member_warnings where user_id = ? and delivered_at is not null and (dispute_resolution is null or dispute_resolution not in (?, ?))) as warnings, '
            .'(select count(*) from commute_demands where passenger_user_id = ? and status = ?) as watching',
            [
                $user->id, BookingStatus::Completed->value,
                $user->id, 'home',
                $user->id, DisputeResolution::Overturned->value, DisputeResolution::Refunded->value,
                $user->id, CommuteDemandStatus::Active->value,
            ],
        );

        return [
            'completedTripsAsPassenger' => (int) ($stats?->completed_trips_as_passenger ?? 0),
            'completedTripsAsDriver' => (int) ($stats?->completed_trips_as_driver ?? 0),
            'ratingAsPassenger' => $stats?->avg_rating_as_passenger === null ? null : (float) $stats->avg_rating_as_passenger,
            'ratingAsDriver' => $stats?->avg_rating_as_driver === null ? null : (float) $stats->avg_rating_as_driver,
            'noShowCount' => (int) ($stats?->no_show_count ?? 0),
            'computedAt' => $stats?->computed_at?->toIso8601String(),
            'ridesCount' => (int) ($stats?->completed_trips_as_passenger ?? 0),
            'rating' => $stats?->avg_rating_as_passenger === null ? null : (float) $stats->avg_rating_as_passenger,
            'onTimeRate' => $stats?->on_time_rate === null ? null : (float) $stats->on_time_rate,
            'ridingSince' => $row?->riding_since === null ? null : substr((string) $row->riding_since, 0, 7),
            'areaLabel' => $row?->area_label === null ? null : (string) $row->area_label,
            'warningsCount' => (int) ($row?->warnings ?? 0),
            'ratingsCount' => (int) ($stats?->rating_count_as_passenger ?? 0),
            'owedPiastres' => DebtStanding::of($user, DebtSide::Passenger)->owedPiastres(),
            'watchingCount' => (int) ($row?->watching ?? 0),
            'photo' => self::photo($user),
        ];
    }

    /**
     * @return array{state: string, rejectionReason: string|null, url: string|null}|null
     */
    public static function photo(User $user): ?array
    {
        if ($user->photo_status === null) {
            return null;
        }

        return [
            'state' => $user->photo_status->value,
            'rejectionReason' => $user->photo_rejection_reason,
            'url' => $user->photo_path === null ? null : url('/api/v1/account/photo'),
        ];
    }

    /**
     * @return array{onTimeRate: float|null, window: int, counts: array{rides: int, lateCancels: int, missedPickups: int, lateAtPickup: int}, recent: list<array{id: string, date: string, kind: string, detail: string|null, status: string, disputeBy: string|null, hoursBefore: int|null, ordinal: int|null, driverFirstName: string|null, reason: string|null}>, ladders: array{lateCancel: array{priceExamplePiastres: int|null, steps: list<array{ordinal: int, kind: string, feePiastres: int}>}, missedPickup: array{priceExamplePiastres: int|null, steps: list<array{ordinal: int, kind: string, feePiastres: int}>}, lateBoarding: array{priceExamplePiastres: int|null, steps: list<array{ordinal: int, kind: string, feePiastres: int}>}}}
     */
    public static function record(User $user, ?UserStat $stats): array
    {
        $since = CarbonImmutable::now()->subDays(self::WINDOW_DAYS);

        $row = DB::connection(ReadConnection::NAME)->selectOne(
            'select (select count(*) from bookings join scheduled_trips on scheduled_trips.id = bookings.scheduled_trip_id where bookings.passenger_user_id = ? and bookings.status = ? and scheduled_trips.departure_at >= ?) as rides, '
            .'(select price_snapshot_piastres from bookings join scheduled_trips on scheduled_trips.id = bookings.scheduled_trip_id where bookings.passenger_user_id = ? and bookings.status = ? order by scheduled_trips.departure_at desc limit 1) as last_price',
            [$user->id, BookingStatus::Completed->value, $since, $user->id, BookingStatus::Completed->value],
        );

        $warnings = MemberWarning::query()
            ->where('user_id', $user->id)
            ->whereNotNull('delivered_at')
            ->where('occurred_on', '>=', $since->toDateString())
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->get();

        $standing = $warnings->filter(fn (MemberWarning $warning): bool => ! in_array($warning->dispute_resolution, [DisputeResolution::Overturned, DisputeResolution::Refunded], true));
        $price = $row?->last_price === null ? null : (int) $row->last_price;
        $recent = [];
        $shown = $warnings->take(self::RECENT);
        $shown->load('booking.scheduledTrip.commuteOffer.driverProfile.user');

        foreach ($shown as $warning) {
            $disputeBy = $warning->delivered_at->addHours(FeeSettings::appealHours());
            $status = match (true) {
                in_array($warning->dispute_resolution, [DisputeResolution::Overturned, DisputeResolution::Refunded], true) => 'removed',
                $warning->fee_status === WarningFeeStatus::Waived => 'waived',
                $warning->disputed_at === null && $disputeBy->isFuture() => 'disputable',
                default => 'counted',
            };

            $recent[] = [
                'id' => (string) $warning->id,
                'date' => $warning->occurred_on->toDateString(),
                'kind' => $warning->kind->value,
                'detail' => $warning->fee_piastres > 0 ? (string) $warning->fee_piastres : null,
                'status' => $status,
                'disputeBy' => $warning->disputed_at === null && $disputeBy->isFuture() ? $disputeBy->toIso8601String() : null,
                'hoursBefore' => self::hoursBefore($warning),
                'ordinal' => $warning->ordinal > 0 ? (int) $warning->ordinal : null,
                'driverFirstName' => $warning->booking?->scheduledTrip?->commuteOffer?->driverProfile?->user?->public_first_name,
                'reason' => self::reason($warning, $status),
            ];
        }

        return [
            'onTimeRate' => $stats?->on_time_rate === null ? null : (float) $stats->on_time_rate,
            'window' => self::WINDOW_DAYS,
            'counts' => [
                'rides' => (int) ($row?->rides ?? 0),
                'lateCancels' => $standing->where('kind', WarningKind::LateCancel)->count(),
                'missedPickups' => $standing->where('kind', WarningKind::NoShow)->count(),
                'lateAtPickup' => $standing->where('kind', WarningKind::LateBoarding)->count(),
            ],
            'recent' => $recent,
            'ladders' => [
                'lateCancel' => self::ladder(WarningKind::LateCancel, $price),
                'missedPickup' => self::ladder(WarningKind::NoShow, $price),
                'lateBoarding' => self::ladder(WarningKind::LateBoarding, $price),
            ],
        ];
    }

    /**
     * @return array{priceExamplePiastres: int|null, steps: list<array{ordinal: int, kind: string, feePiastres: int}>}
     */
    private static function ladder(WarningKind $kind, ?int $price): array
    {
        $steps = [];

        for ($ordinal = 1; $ordinal <= self::LADDER_STEPS; $ordinal++) {
            $points = PassengerFees::basisPoints($kind, $ordinal);

            $steps[] = [
                'ordinal' => $ordinal,
                'kind' => $points > 0 ? 'fee' : 'warning',
                'feePiastres' => $price === null ? 0 : intdiv($price * $points, 10_000),
            ];
        }

        return ['priceExamplePiastres' => $price, 'steps' => $steps];
    }

    /**
     * "6 h before pickup": how long before the pickup she cancelled. Only a late cancel has one.
     */
    private static function hoursBefore(MemberWarning $warning): ?int
    {
        $booking = $warning->booking;

        if ($warning->kind !== WarningKind::LateCancel || $booking?->cancelled_at === null) {
            return null;
        }

        $pickup = $booking->agreed_pickup_at ?? $booking->scheduledTrip?->departure_at;

        return $pickup === null ? null : (int) max(0, floor($booking->cancelled_at->diffInMinutes($pickup, false) / 60));
    }

    /**
     * Why a waived fee or a removed warning stopped counting: the seat was taken again
     * (`seat_refilled`), the day did not run (`trip_cancelled`), or staff overturned it on her
     * appeal (`overturned`, or `refunded` when the ride money was returned too).
     */
    private static function reason(MemberWarning $warning, string $status): ?string
    {
        return match ($status) {
            'removed' => $warning->dispute_resolution?->value,
            'waived' => match (true) {
                $warning->dispute_resolution === DisputeResolution::Overturned => DisputeResolution::Overturned->value,
                $warning->booking?->scheduledTrip === null,
                in_array($warning->booking->scheduledTrip->status, [ScheduledTripStatus::Cancelled, ScheduledTripStatus::Expired], true) => 'trip_cancelled',
                ChargePendingFeesAction::wasRefilled($warning->booking) => 'seat_refilled',
                default => null,
            },
            default => null,
        };
    }
}
