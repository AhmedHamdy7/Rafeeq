<?php

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Support\NearPlace;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\DemandPoint;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

final class DetourCountingGeoEngine implements GeoQueryEngine
{
    public int $detours = 0;

    public function __construct(private GeoQueryEngine $inner) {}

    public function distanceMeters(Coordinate $a, Coordinate $b): Distance
    {
        return $this->inner->distanceMeters($a, $b);
    }

    public function routeBetween(Coordinate $from, Coordinate $to, array $via = []): Route
    {
        return $this->inner->routeBetween($from, $to, $via);
    }

    public function routeArrivingBy(Coordinate $from, Coordinate $to, array $via, CarbonImmutable $arriveBy): Route
    {
        return $this->inner->routeArrivingBy($from, $to, $via, $arriveBy);
    }

    public function routeLeavingAt(Coordinate $from, Coordinate $to, array $via, CarbonImmutable $departAt): Route
    {
        return $this->inner->routeLeavingAt($from, $to, $via, $departAt);
    }

    public function walkingRoute(Coordinate $from, Coordinate $to, string $stopKey): Route
    {
        return $this->inner->walkingRoute($from, $to, $stopKey);
    }

    public function detourMinutes(Route $original, Coordinate $pickup): float
    {
        $this->detours++;

        return $this->inner->detourMinutes($original, $pickup);
    }

    public function overlapPercent(Route $a, Route $b): float
    {
        return $this->inner->overlapPercent($a, $b);
    }

    public function progressAlongRoute(Route $route, Coordinate $point): float
    {
        return $this->inner->progressAlongRoute($route, $point);
    }

    public function distanceFromRoute(Route $route, Coordinate $point): Distance
    {
        return $this->inner->distanceFromRoute($route, $point);
    }
}

function pickupDemand(float $lat, float $lng): CommuteDemand
{
    return CommuteDemand::factory()->create([
        'origin_lat' => $lat,
        'origin_lng' => $lng,
        'origin_point' => new Coordinate($lat, $lng),
        'dest_lat' => 30.0714,
        'dest_lng' => 30.9716,
        'destination_point' => new Coordinate(30.0714, 30.9716),
        'status' => CommuteDemandStatus::Active,
        'direction' => CommuteDirection::Going,
        'origin_label' => 'Mariam home, street 9',
    ]);
}

beforeEach(function () {
    Storage::fake('documents');
    $this->token = approvedDriver(phone: '01012345672', devicePublicId: 'pickups-1');
    $this->commuteId = readyCommute($this->token, Vehicle::query()->sole()->id);
    $this->places = collect(range(1, 8))->map(function (int $step): Place {
        $t = $step / 10;

        return Place::factory()->create([
            'name' => "Stop {$step}",
            'name_ar' => "محطة {$step}",
            'lat' => 30.0594 + (30.0714 - 30.0594) * $t,
            'lng' => 31.4913 + (30.9716 - 31.4913) * $t,
            'point' => new Coordinate(30.0594 + (30.0714 - 30.0594) * $t, 31.4913 + (30.9716 - 31.4913) * $t),
            'is_public' => true,
        ]);
    });
    NearPlace::forget();

    foreach ($this->places as $index => $place) {
        foreach (range(0, $index) as $ignored) {
            pickupDemand($place->lat + 0.0005, $place->lng);
        }
    }

    pickupDemand(30.2, 31.2);
});

it('builds pickup points snapped to public places, most riders first, never homes (D-04)', function () {
    $counting = new DetourCountingGeoEngine(app(GeoQueryEngine::class));
    app()->instance(GeoQueryEngine::class, $counting);

    $data = test()->flushHeaders()->withToken($this->token)->getJson("/api/v1/commutes/{$this->commuteId}/road-pickups")->assertOk()->json('data');
    $shown = [...$data['suggested'], ...$data['candidates']];

    expect(DemandPoint::query()->count())->toBe(8)
        ->and($counting->detours)->toBeLessThanOrEqual(6)
        ->and(count($shown))->toBe(6)
        ->and(collect($shown)->pluck('riders')->max())->toBe(8)
        ->and($data['moreRiders'])->toBe(1 + 2)
        ->and($data['maxPickups'])->toBe(3)
        ->and($data['pickupsLeft'])->toBe(3)
        ->and($data['road'])->toHaveKeys(['polyline', 'km', 'minutes'])
        ->and(json_encode($data))->not->toContain('Mariam');
});

it('drops a pickup point once its riders stop watching', function () {
    CommuteDemand::query()->update(['status' => CommuteDemandStatus::Cancelled->value]);
    CommuteDemand::query()->first()->touch();

    expect(DemandPoint::query()->count())->toBe(0);
});
