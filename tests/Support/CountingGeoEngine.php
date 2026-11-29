<?php

namespace Tests\Support;

use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\StraightLineGeoEngine;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use Carbon\CarbonImmutable;

final class CountingGeoEngine implements GeoQueryEngine
{
    public int $routingCalls = 0;

    private StraightLineGeoEngine $inner;

    public function __construct()
    {
        $this->inner = new StraightLineGeoEngine;
    }

    public function distanceMeters(Coordinate $a, Coordinate $b): Distance
    {
        return $this->inner->distanceMeters($a, $b);
    }

    public function routeBetween(Coordinate $from, Coordinate $to, array $via = []): Route
    {
        $this->routingCalls++;

        return $this->inner->routeBetween($from, $to, $via);
    }

    public function routeArrivingBy(Coordinate $from, Coordinate $to, array $via, CarbonImmutable $arriveBy): Route
    {
        $this->routingCalls++;

        return $this->inner->routeArrivingBy($from, $to, $via, $arriveBy);
    }

    public function routeLeavingAt(Coordinate $from, Coordinate $to, array $via, CarbonImmutable $departAt): Route
    {
        $this->routingCalls++;

        return $this->inner->routeLeavingAt($from, $to, $via, $departAt);
    }

    public function walkingRoute(Coordinate $from, Coordinate $to, string $stopKey): Route
    {
        $this->routingCalls++;

        return $this->inner->walkingRoute($from, $to, $stopKey);
    }

    public function detourMinutes(Route $original, Coordinate $pickup): float
    {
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
