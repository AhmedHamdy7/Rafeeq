<?php

namespace App\Domains\Driver\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Support\DriverInbox;
use App\Domains\Card\Support\DriveCardState;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\DaysLabel;
use App\Domains\Matching\Support\TripsRidersNeed;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\DebtStanding;
use App\Domains\Payment\Support\DriverFeeWeek;
use App\Domains\Payment\Support\SettlementWeek;
use App\Http\Resources\LocalisedLabel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class DriverDrives
{
    public const int SHOWN = 3;

    public const string TIMEZONE = 'Africa/Cairo';

    /**
     * @return array{items: list<array{id: string, riders: int, originLabel: string|null, destinationLabel: string|null, daysMask: int, firstDriveDate: string|null, going: array{arriveByLocal: string, riders: int}, wayBack: array{leaveAtLocal: string, riders: int}|null, free: array{fromLocal: string, toLocal: string, hours: int, nearLabel: string|null}|null, keepPerDrivePiastres: int}>, total: int}
     */
    private static function ridersNeedTrip(string $driverId): array
    {
        $page = TripsRidersNeed::page(TripsRidersNeed::homeOf($driverId), null, self::SHOWN);

        return ['items' => $page['items'], 'total' => $page['total']];
    }

    /**
     * @return array{requests: array{needsYou: int, rows: list<array{seatRequestId: string, firstName: string|null, kind: string, leg: string, daysLabel: string, fit: string}>, waitingList: int}|null, today: array{date: string, items: list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>, total: int}, draft: array{commuteId: string, stepsDone: int, stepsTotal: int, missing: list<string>, legs: list<array{leg: string, label: string|null, state: string}>}|null, trips: array{items: list<array{commuteId: string, label: string|null, daysLabel: string, legs: list<string>, seats: int, status: string, pausedFrom: string|null}>, total: int}, week: array{from: string, to: string, days: list<array{date: string, drives: list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>}>, total: int, noDrives: list<string>}, fee: array{soFarPiastres: int, projectedPiastres: int, dueAt: string, weekSoFarPiastres: int, weekFrom: string, weekTo: string, overdue: array{owedPiastres: int, lateFeePiastres: int, dueAt: string, stopsDrivingAt: string|null}|null}, ridersNeedTrip: array{items: list<array{id: string, riders: int, originLabel: string|null, destinationLabel: string|null, daysMask: int, firstDriveDate: string|null, going: array{arriveByLocal: string, riders: int}, wayBack: array{leaveAtLocal: string, riders: int}|null, free: array{fromLocal: string, toLocal: string, hours: int, nearLabel: string|null}|null, keepPerDrivePiastres: int}>, total: int}}
     */
    public static function aggregate(string $driverId): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $weekFrom = SettlementWeek::current();
        $commutes = self::commutes($driverId);
        $drives = self::drives($commutes, $weekFrom, self::weekEnd($weekFrom));
        $todays = array_values(array_filter($drives, fn (array $drive): bool => $drive['date'] === $today));
        $week = self::shapeWeek($drives, $weekFrom, $today, self::SHOWN);

        return [
            'requests' => self::requests($driverId),
            'today' => ['date' => $today, 'items' => array_slice($todays, 0, self::SHOWN), 'total' => count($todays)],
            'draft' => self::draft($commutes),
            'trips' => self::trips($commutes),
            'week' => $week,
            'fee' => self::fee($driverId),
            'ridersNeedTrip' => self::ridersNeedTrip($driverId),
        ];
    }

    /**
     * @return array{date: string, items: list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>, total: int}
     */
    public static function today(string $driverId): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $drives = self::drives(self::commutes($driverId), $today, $today);

        return ['date' => $today, 'items' => $drives, 'total' => count($drives)];
    }

    /**
     * @return array{from: string, to: string, days: list<array{date: string, drives: list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>}>, total: int, noDrives: list<string>}
     */
    public static function week(string $driverId, string $from): array
    {
        $from = SettlementWeek::weekOf(CarbonImmutable::parse($from, self::TIMEZONE));

        return self::shapeWeek(self::drives(self::commutes($driverId), $from, self::weekEnd($from)), $from);
    }

    /**
     * @param  list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>  $drives
     * @return array{from: string, to: string, days: list<array{date: string, drives: list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>}>, total: int, noDrives: list<string>}
     */
    private static function shapeWeek(array $drives, string $from, ?string $startAt = null, ?int $limit = null): array
    {
        $to = self::weekEnd($from);

        $byDate = [];
        $noDrives = [];

        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $those = array_values(array_filter($drives, fn (array $drive): bool => $drive['date'] === $date));

            if ($those === []) {
                $noDrives[] = $date;

                continue;
            }

            if ($startAt === null || $date >= $startAt) {
                $byDate[] = ['date' => $date, 'drives' => $those];
            }
        }

        return [
            'from' => $from,
            'to' => $to,
            'days' => $limit === null ? $byDate : array_slice($byDate, 0, $limit),
            'total' => count($drives),
            'noDrives' => $noDrives,
        ];
    }

    /**
     * @return Collection<int, CommuteOffer>
     */
    private static function commutes(string $driverId): Collection
    {
        return CommuteOffer::query()
            ->where('driver_profile_id', $driverId)
            ->where('status', '!=', CommuteOfferStatus::Archived->value)
            ->with(['locations', 'schedule'])
            ->select('commute_offers.*')
            ->addSelect([
                'first_arrive_by' => DB::table('commute_weekday_schedules')
                    ->whereColumn('commute_weekday_schedules.commute_offer_id', 'commute_offers.id')
                    ->orderBy('weekday_bit')
                    ->select('promised_arrival_time')
                    ->limit(1),
                'first_leave_at' => DB::table('commute_weekday_schedules')
                    ->whereColumn('commute_weekday_schedules.commute_offer_id', 'commute_offers.id')
                    ->orderBy('weekday_bit')
                    ->select('promised_departure_time')
                    ->limit(1),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    private static function weekEnd(string $from): string
    {
        return CarbonImmutable::parse($from)->addDays(6)->toDateString();
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return list<array{tripId: string, date: string, leg: string, leaveAtLocal: string, destinationLabel: string|null, riders: int, seatsTaken: int, seatsTotal: int, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: ?string, priority: int, updatedAt: ?string}}>
     */
    private static function drives(Collection $commutes, string $from, string $to): array
    {
        $live = $commutes->filter(fn (CommuteOffer $commute): bool => in_array($commute->status, [CommuteOfferStatus::Active, CommuteOfferStatus::AwaitingVerification], true));

        if ($live->isEmpty()) {
            return [];
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $byId = $live->keyBy('id');

        $trips = ScheduledTrip::query()
            ->whereIn('commute_offer_id', $live->modelKeys())
            ->whereBetween('trip_date', [$from, $to])
            ->whereNotIn('status', [ScheduledTripStatus::Cancelled->value, ScheduledTripStatus::Expired->value])
            ->withCount(['bookings as riders_count' => fn ($query) => $query->whereIn('status', [BookingStatus::Confirmed->value, BookingStatus::Completed->value])])
            ->addSelect([
                'rider_names' => DB::table('bookings')
                    ->join('users', 'users.id', '=', 'bookings.passenger_user_id')
                    ->whereColumn('bookings.scheduled_trip_id', 'scheduled_trips.id')
                    ->whereIn('bookings.status', [BookingStatus::Confirmed->value, BookingStatus::Completed->value])
                    ->selectRaw("GROUP_CONCAT(users.public_first_name ORDER BY bookings.created_at, bookings.id SEPARATOR '\\n')"),
                'finished_at' => DB::table('trip_sessions')
                    ->whereColumn('trip_sessions.scheduled_trip_id', 'scheduled_trips.id')
                    ->whereNotNull('completed_at')
                    ->select('completed_at')
                    ->limit(1),
            ])
            ->orderBy('departure_at')
            ->orderBy('id')
            ->get();

        return $trips
            ->map(function (ScheduledTrip $trip) use ($byId, $today): array {
                $commute = $byId->get($trip->commute_offer_id);
                $date = $trip->trip_date->toDateString();
                $done = $trip->getAttribute('finished_at');
                $names = $trip->getAttribute('rider_names');

                return [
                    'tripId' => (string) $trip->id,
                    'commuteId' => (string) $trip->commute_offer_id,
                    'date' => $date,
                    'leg' => $commute?->direction === CommuteDirection::Return ? 'return' : 'going',
                    'leaveAtLocal' => $trip->departure_local->format('Y-m-d H:i:s'),
                    'destinationLabel' => LocalisedLabel::location($commute?->locations->firstWhere('type', CommuteLocationType::Destination)),
                    'riders' => (int) $trip->riders_count,
                    'riderNames' => self::names($names),
                    'finishedAtLocal' => $done === null ? null : CarbonImmutable::parse((string) $done, 'UTC')->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s'),
                    'seatsTaken' => (int) $trip->seats_taken,
                    'seatsTotal' => (int) $trip->seats_total,
                    'card' => DriveCardState::forDriver($trip->status, $date === $today, $trip->updated_at)->toArray(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{needsYou: int, rows: list<array{seatRequestId: string, firstName: string|null, kind: string, leg: string, daysLabel: string, fit: string}>, waitingList: int}|null
     */
    private static function requests(string $driverId): ?array
    {
        $counts = DriverInbox::counts($driverId);

        if ($counts['needsYou'] === 0) {
            return null;
        }

        $rows = DB::table('seat_requests')
            ->join('commute_offers', 'commute_offers.id', '=', 'seat_requests.commute_offer_id')
            ->join('users', 'users.id', '=', 'seat_requests.passenger_user_id')
            ->leftJoin('scheduled_trips', 'scheduled_trips.id', '=', 'seat_requests.scheduled_trip_id')
            ->where('commute_offers.driver_profile_id', $driverId)
            ->where('seat_requests.status', SeatRequestStatus::Pending->value)
            ->orderByRaw("CASE WHEN seat_requests.fit_level = 'fits' THEN 0 ELSE 1 END")
            ->orderBy('seat_requests.expires_at')
            ->orderBy('seat_requests.id')
            ->limit(self::SHOWN)
            ->get([
                'seat_requests.id',
                'seat_requests.commitment',
                'seat_requests.requested_days_mask',
                'seat_requests.fit_level',
                'seat_requests.route_impact',
                'seat_requests.requested_pickup_label',
                'users.public_first_name',
                'commute_offers.direction',
                'scheduled_trips.trip_date',
            ]);

        return [
            'needsYou' => $counts['needsYou'],
            'rows' => $rows->map(fn ($row): array => [
                'seatRequestId' => (string) $row->id,
                'firstName' => $row->public_first_name,
                'kind' => (string) $row->commitment,
                'leg' => $row->direction === CommuteDirection::Return->value ? 'return' : 'going',
                'daysLabel' => $row->trip_date !== null
                    ? DaysLabel::ofDate(CarbonImmutable::parse($row->trip_date))
                    : DaysLabel::ofMask((int) $row->requested_days_mask),
                'fit' => $row->fit_level ?? 'costs',
                'addedMinutes' => ($row->fit_level ?? 'costs') === 'fits' ? 0 : self::addedMinutes($row->route_impact),
                'pickupLabel' => $row->requested_pickup_label,
            ])->values()->all(),
            'waitingList' => $counts['waitingList'],
        ];
    }

    /**
     * @return array{commuteId: string, stepsDone: int, stepsTotal: int, missing: list<string>, legs: list<array{leg: string, label: string|null, state: string}>}|null
     */
    public static function draftOf(string $driverId): ?array
    {
        return self::draft(self::commutes($driverId));
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array{commuteId: string, stepsDone: int, stepsTotal: int, missing: list<string>, legs: list<array{leg: string, label: string|null, state: string}>}|null
     */
    private static function draft(Collection $commutes): ?array
    {
        $draft = $commutes
            ->filter(fn (CommuteOffer $commute): bool => $commute->status === CommuteOfferStatus::Draft && $commute->return_of_commute_id === null)
            ->sortByDesc('created_at')
            ->first();

        if ($draft === null) {
            return null;
        }

        $return = $commutes->first(fn (CommuteOffer $commute): bool => $commute->return_of_commute_id === $draft->id);
        $route = self::hasRoute($draft);
        $schedule = (int) ($draft->schedule?->days_mask ?? 0) > 0;
        $seats = (int) $draft->seats_total > 0 && $draft->vehicle_id !== null;

        return [
            'commuteId' => (string) $draft->id,
            'stepsDone' => (int) $route + (int) $schedule + (int) $seats,
            'stepsTotal' => 3,
            'missing' => array_values(array_filter([$route ? null : 'route', $schedule ? null : 'days', $schedule ? null : 'time', $seats ? null : 'seats'])),
            'legs' => array_values(array_filter([
                ['leg' => 'going', 'label' => self::label($draft), 'state' => $route && $schedule ? 'set' : 'not_published'],
                $return === null ? null : ['leg' => 'return', 'label' => self::label($return), 'state' => self::hasRoute($return) && (int) ($return->schedule?->days_mask ?? 0) > 0 ? 'set' : 'not_published'],
            ])),
        ];
    }

    /**
     * @param  Collection<int, CommuteOffer>  $commutes
     * @return array{items: list<array{commuteId: string, label: string|null, daysLabel: string, legs: list<string>, seats: int, status: string, pausedFrom: string|null}>, total: int}
     */
    private static function trips(Collection $commutes): array
    {
        $live = $commutes->filter(fn (CommuteOffer $commute): bool => in_array($commute->status, [CommuteOfferStatus::Active, CommuteOfferStatus::AwaitingVerification], true));
        $liveIds = $live->modelKeys();

        $items = $live
            ->filter(fn (CommuteOffer $commute): bool => $commute->return_of_commute_id === null || ! in_array($commute->return_of_commute_id, $liveIds, true))
            ->map(function (CommuteOffer $commute) use ($live): array {
                $return = $commute->direction === CommuteDirection::Return
                    ? null
                    : $live->first(fn (CommuteOffer $other): bool => $other->return_of_commute_id === $commute->id);

                return [
                    'commuteId' => (string) $commute->id,
                    'label' => self::label($commute),
                    'daysLabel' => DaysLabel::ofMask((int) ($commute->schedule?->days_mask ?? 0)),
                    'legs' => $commute->direction === CommuteDirection::Return ? ['return'] : array_values(array_filter(['going', $return === null ? null : 'return'])),
                    'seats' => (int) $commute->seats_total,
                    ...self::times($commute),
                    'status' => self::tripStatus($commute),
                    'pausedFrom' => $commute->paused_from?->toDateString(),
                ];
            })
            ->values();

        return ['items' => $items->take(self::SHOWN)->all(), 'total' => $items->count()];
    }

    private static function addedMinutes(?string $impact): ?int
    {
        $minutes = $impact === null ? null : (json_decode($impact, true)['addedMinutes'] ?? null);

        return $minutes === null ? null : (int) $minutes;
    }

    /**
     * @return array{arriveByLocal: string|null, leaveAtLocal: string|null}
     */
    private static function times(CommuteOffer $commute): array
    {
        $arrive = $commute->getAttribute('first_arrive_by');
        $leave = $commute->getAttribute('first_leave_at') ?? $commute->schedule?->departure_time;

        return [
            'arriveByLocal' => $commute->direction === CommuteDirection::Return || $arrive === null ? null : substr((string) $arrive, 0, 5),
            'leaveAtLocal' => $leave === null ? null : substr((string) $leave, 0, 5),
        ];
    }

    public static function tripStatus(CommuteOffer $commute): string
    {
        if ($commute->status === CommuteOfferStatus::AwaitingVerification) {
            return 'waiting';
        }

        if ($commute->operation === CommuteOperation::Paused) {
            return 'paused';
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        if ($commute->intake === CommuteIntake::PausedForPause && $commute->paused_from !== null && CarbonImmutable::parse($commute->paused_from->toDateString(), self::TIMEZONE)->greaterThan($today)) {
            return 'pausing';
        }

        return 'open';
    }

    /**
     * @return array{soFarPiastres: int, projectedPiastres: int, dueAt: string, weekSoFarPiastres: int, weekFrom: string, weekTo: string, overdue: array{owedPiastres: int, lateFeePiastres: int, dueAt: string, stopsDrivingAt: string|null}|null}
     */
    private static function fee(string $driverId): array
    {
        $balance = max(0, DebtLedger::balanceOf($driverId, DebtSide::Driver));
        $current = SettlementWeek::current();
        $dueAt = SettlementWeek::dueAt($current);
        $overdue = null;

        $thisWeek = (int) DB::table('debt_entries')
            ->where('user_id', $driverId)
            ->where('side', DebtSide::Driver->value)
            ->where('amount_piastres', '>', 0)
            ->where('week_of', '>=', $current)
            ->sum('amount_piastres');

        if ($balance > $thisWeek) {
            $standing = DebtStanding::of($driverId, DebtSide::Driver);
            $dueAt = $standing->dueAt();

            if ($standing->overduePiastres > 0) {
                $overdue = [
                    'owedPiastres' => $standing->overduePiastres,
                    'lateFeePiastres' => $standing->lateFeePiastres,
                    'dueAt' => $dueAt->utc()->toIso8601String(),
                    'stopsDrivingAt' => $standing->stopsDrivingAt()?->utc()->toIso8601String(),
                ];
            }
        }

        return [
            'soFarPiastres' => $balance,
            'projectedPiastres' => $balance + DriverFeeWeek::of($driverId)->upcomingPiastres,
            'dueAt' => $dueAt->utc()->toIso8601String(),
            'weekSoFarPiastres' => $thisWeek,
            'weekFrom' => $current,
            'weekTo' => CarbonImmutable::parse($current, SettlementWeek::TIMEZONE)->addDays(6)->toDateString(),
            'overdue' => $overdue,
        ];
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $names): array
    {
        $list = [];

        foreach ($names === null || $names === '' ? [] : explode("\n", (string) $names) as $name) {
            $list[] = (string) $name;
        }

        return $list;
    }

    private static function hasRoute(CommuteOffer $commute): bool
    {
        return $commute->locations->contains('type', CommuteLocationType::Origin)
            && $commute->locations->contains('type', CommuteLocationType::Destination);
    }

    private static function label(CommuteOffer $commute): ?string
    {
        $from = LocalisedLabel::location($commute->locations->firstWhere('type', CommuteLocationType::Origin));
        $to = LocalisedLabel::location($commute->locations->firstWhere('type', CommuteLocationType::Destination));

        $joined = implode(' → ', array_filter([$from, $to]));

        return $joined === '' ? null : $joined;
    }
}
