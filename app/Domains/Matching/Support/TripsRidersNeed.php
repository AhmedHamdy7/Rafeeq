<?php

namespace App\Domains\Matching\Support;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Booking\Support\BookingRules;
use App\Domains\Commute\Support\PricingSettings;
use App\Domains\Commute\Support\SeatPriceQuote;
use App\Domains\Driver\Enums\VehicleTier;
use App\Domains\Geo\Support\Geohash;
use App\Domains\Geo\Support\Haversine;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Geo\Support\StraightLineGeoEngine;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Matching\Actions\BuildDemandTripsAction;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class TripsRidersNeed
{
    public const int PAGE = 20;

    public const int SEATS = 3;

    private const string TIMEZONE = 'Africa/Cairo';

    private const int ROAD_FACTOR_PERCENT = 130;

    /**
     * @return Builder<DemandTrip>
     */
    public static function query(?Coordinate $near): Builder
    {
        return DemandTrip::query()
            ->when($near !== null, fn (Builder $query) => $query->whereIn('origin_geohash', Geohash::cover(
                $near,
                max(1, (int) PlatformSetting::value('search.popular_radius_meters', config('rafeeq.search.popular_radius_meters'))),
                BuildDemandTripsAction::CELL,
            )));
    }

    /**
     * @return array{total: int, items: list<array{id: string, riders: int, originLabel: string|null, destinationLabel: string|null, daysMask: int, firstDriveDate: string|null, going: array{arriveByLocal: string, riders: int}, wayBack: array{leaveAtLocal: string, riders: int}|null, free: array{fromLocal: string, toLocal: string, hours: int, nearLabel: string|null}|null, keepPerDrivePiastres: int}>, nextCursor: string|null}
     */
    public static function page(?Coordinate $near, ?string $cursor, int $limit = self::PAGE): array
    {
        $query = self::query($near);
        $total = $cursor === null ? null : (clone $query)->count();

        if ($cursor !== null && str_contains($cursor, ':')) {
            [$riders, $key] = explode(':', $cursor, 2);
            $query->where(fn (Builder $after) => $after
                ->where('riders', '<', (int) $riders)
                ->orWhere(fn (Builder $same) => $same->where('riders', (int) $riders)->where('cluster_key', '>', $key)));
        }

        $rows = $query->select('demand_trips.*')->selectRaw('count(*) over () as matching_total')->orderByDesc('riders')->orderBy('cluster_key')->limit($limit + 1)->get();
        $total ??= (int) ($rows->first()?->getAttribute('matching_total') ?? 0);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $items = [];

        foreach ($rows as $row) {
            $items[] = self::item($row);
        }

        $last = $rows->last();

        return [
            'total' => $total,
            'items' => $items,
            'nextCursor' => $more && $last !== null ? $last->riders.':'.$last->cluster_key : null,
        ];
    }

    public static function homeOf(string $userId): ?Coordinate
    {
        $home = UserPlace::query()->where('user_id', $userId)->where('kind', UserPlaceKind::Home->value)->first(['lat', 'lng']);

        return $home?->coordinate();
    }

    /**
     * @return array{id: string, riders: int, originLabel: string|null, destinationLabel: string|null, daysMask: int, firstDriveDate: string|null, going: array{arriveByLocal: string, riders: int}, wayBack: array{leaveAtLocal: string, riders: int}|null, free: array{fromLocal: string, toLocal: string, hours: int, nearLabel: string|null}|null, keepPerDrivePiastres: int}
     */
    public static function item(DemandTrip $trip): array
    {
        $arrive = substr((string) $trip->arrive_by, 0, 5);
        $leave = $trip->way_back_leave === null ? null : substr((string) $trip->way_back_leave, 0, 5);

        return [
            'id' => (string) $trip->cluster_key,
            'riders' => $trip->riders,
            'originLabel' => $trip->origin_label,
            'destinationLabel' => $trip->dest_label,
            'daysMask' => $trip->days_mask,
            'firstDriveDate' => self::firstDrives($trip, 1)['dates'][0] ?? null,
            'going' => ['arriveByLocal' => $arrive, 'riders' => $trip->riders],
            'wayBack' => $leave === null ? null : ['leaveAtLocal' => $leave, 'riders' => $trip->way_back_riders],
            'free' => $leave === null ? null : [
                'fromLocal' => $arrive,
                'toLocal' => $leave,
                'hours' => (int) max(0, floor((self::minutes($leave) - self::minutes($arrive)) / 60)),
                'nearLabel' => $trip->dest_label,
            ],
            'keepPerDrivePiastres' => self::keepPerSeat($trip) * min(self::SEATS, $trip->riders),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(DemandTrip $trip): array
    {
        $item = self::item($trip);
        $first = self::firstDrives($trip, 3);
        $driveMinutes = self::driveMinutes($trip);
        $arrive = self::minutes($item['going']['arriveByLocal']);
        $leaveGoing = $arrive - $driveMinutes;
        $legs = $item['wayBack'] === null ? 1 : 2;
        $days = count(DaysMask::fromBits($trip->days_mask)->bits());
        $pickups = [];
        $origin = $trip->origin();
        $previous = $origin;
        $clock = $leaveGoing;

        foreach (self::inRoadOrder($trip) as $index => $pickup) {
            $point = new Coordinate((float) $pickup['lat'], (float) $pickup['lng']);
            $added = $index === 0 ? 0 : self::legMinutes($previous, $point);
            $clock += $index === 0 ? self::legMinutes($origin, $point) : $added;
            $previous = $point;

            $pickups[] = [
                'label' => $pickup['label'] ?? $trip->origin_label,
                'riders' => (int) ($pickup['riders'] ?? 0),
                'lat' => (float) $pickup['lat'],
                'lng' => (float) $pickup['lng'],
                'plannedLocal' => self::clock($clock),
                'addedMinutes' => $added,
            ];
        }

        $road = [$origin, ...array_map(fn (array $pickup): Coordinate => new Coordinate($pickup['lat'], $pickup['lng']), $pickups), $trip->destination()];

        $firstDrives = [];

        foreach ($first['dates'] as $date) {
            $firstDrives[] = ['date' => (string) $date];
        }

        $day = [
            ['kind' => 'leave', 'local' => self::clock($leaveGoing)],
            ['kind' => 'arrive', 'local' => $item['going']['arriveByLocal']],
        ];

        if ($item['wayBack'] !== null) {
            $back = self::minutes($item['wayBack']['leaveAtLocal']);
            $day[] = ['kind' => 'free', 'local' => $item['going']['arriveByLocal'], 'hours' => $item['free']['hours'] ?? 0];
            $day[] = ['kind' => 'leave_back', 'local' => $item['wayBack']['leaveAtLocal']];
            $day[] = ['kind' => 'back', 'local' => self::clock($back + $driveMinutes)];
        }

        return [
            ...$item,
            'origin' => ['lat' => $origin->lat, 'lng' => $origin->lng],
            'destination' => ['lat' => $trip->destination()->lat, 'lng' => $trip->destination()->lng],
            'polyline' => Polyline::encode(StraightLineGeoEngine::dense($road)),
            'pickups' => $pickups,
            'day' => $day,
            'firstDrives' => $firstDrives,
            'tooSoon' => $first['tooSoon'] === null ? null : ['date' => $first['tooSoon']],
            'keep' => [
                'seats' => (int) min(self::SEATS, $trip->riders),
                'seatPricePiastres' => self::quote($trip)->seatPricePiastres,
                'perDrivePiastres' => $item['keepPerDrivePiastres'],
                'perWeekPiastres' => $item['keepPerDrivePiastres'] * $legs * $days,
            ],
        ];
    }

    /**
     * @return array{dates: list<string>, tooSoon: string|null}
     */
    public static function firstDrives(DemandTrip $trip, int $count): array
    {
        $mask = DaysMask::fromBits($trip->days_mask);
        $earliest = CarbonImmutable::now()->addHours(BookingRules::firstTripMinHours());
        $day = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $dates = [];
        $tooSoon = null;

        for ($i = 0; $i < 21 && count($dates) < $count; $i++, $day = $day->addDay()) {
            if (! $mask->includesDate($day)) {
                continue;
            }

            $at = CarbonImmutable::parse($day->toDateString().' '.$trip->arrive_by, self::TIMEZONE);

            if ($at->lt($earliest)) {
                $tooSoon ??= $day->toDateString();

                continue;
            }

            $dates[] = $day->toDateString();
        }

        return ['dates' => $dates, 'tooSoon' => $tooSoon];
    }

    public static function routeMeters(DemandTrip $trip): int
    {
        return (int) round(Haversine::between($trip->origin(), $trip->destination())->metres * self::ROAD_FACTOR_PERCENT / 100);
    }

    private static function keepPerSeat(DemandTrip $trip): int
    {
        return self::quote($trip)->driverSharePiastres;
    }

    private static function quote(DemandTrip $trip): SeatPriceQuote
    {
        $tier = VehicleTier::Standard;

        return SeatPriceQuote::compute(
            routeDistanceMeters: self::routeMeters($trip),
            tier: $tier,
            kmRatePiastres: PricingSettings::kmRatePiastres($tier),
            approvedSeats: self::SEATS,
            minSeatDivisor: PricingSettings::minSeatDivisor(),
            commissionRatePercent: PricingSettings::commissionRatePercent(),
            minCommissionPiastres: PricingSettings::minCommissionPiastres(),
            roundingStepPiastres: PricingSettings::roundingStepPiastres(),
        );
    }

    /**
     * The pickups as the car meets them: by how far along the way from the start each one is.
     *
     * @return list<array<string, mixed>>
     */
    private static function inRoadOrder(DemandTrip $trip): array
    {
        $pickups = array_values(array_filter($trip->pickups, fn ($pickup): bool => is_array($pickup) && isset($pickup['lat'], $pickup['lng'])));
        $origin = $trip->origin();

        usort($pickups, fn (array $a, array $b): int => Haversine::between($origin, new Coordinate((float) $a['lat'], (float) $a['lng']))->metres
            <=> Haversine::between($origin, new Coordinate((float) $b['lat'], (float) $b['lng']))->metres);

        return $pickups;
    }

    private static function legMinutes(Coordinate $from, Coordinate $to): int
    {
        return (int) max(1, ceil(Haversine::between($from, $to)->metres * self::ROAD_FACTOR_PERCENT / 100 / 500));
    }

    private static function driveMinutes(DemandTrip $trip): int
    {
        return (int) max(10, ceil(self::routeMeters($trip) / 500));
    }

    private static function minutes(string $clock): int
    {
        return ((int) substr($clock, 0, 2)) * 60 + (int) substr($clock, 3, 2);
    }

    private static function clock(int $minutes): string
    {
        $minutes = (($minutes % 1440) + 1440) % 1440;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
