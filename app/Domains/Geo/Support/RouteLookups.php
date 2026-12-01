<?php

namespace App\Domains\Geo\Support;

use App\Domains\Geo\Exceptions\RouteUnmeasurable;
use App\Domains\Geo\Models\RouteCache;
use App\Domains\Geo\ValueObjects\Route;
use Closure;
use Illuminate\Support\Facades\Cache;

final class RouteLookups
{
    private const string PROVIDER_DOWN_KEY = 'geo:provider-down';

    private int $depth = 0;

    /** @var array<string, Route> */
    private array $routes = [];

    /** @var array<string, int> */
    private array $hits = [];

    /** @var array<string, mixed> */
    private array $remembered = [];

    private ?float $deadline = null;

    private bool $providerDown = false;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function measuring(Closure $work, ?int $budgetMs = null): mixed
    {
        $outermost = $this->depth === 0;
        $this->depth++;

        if ($budgetMs !== null && $this->deadline === null) {
            $this->deadline = self::now() + $budgetMs / 1000;
        }

        try {
            return $work();
        } finally {
            $this->depth--;

            if ($outermost) {
                $this->flushHits();
                $this->routes = [];
                $this->remembered = [];
                $this->deadline = null;
                $this->providerDown = false;
            }
        }
    }

    public function isMeasuring(): bool
    {
        return $this->depth > 0;
    }

    public function known(string $key): ?Route
    {
        return $this->isMeasuring() ? ($this->routes[$key] ?? null) : null;
    }

    public function keep(string $key, Route $route): void
    {
        if ($this->isMeasuring() && ! $route->isFallback) {
            $this->routes[$key] = $route;
        }
    }

    public function hit(RouteCache $cached): void
    {
        if (! $this->isMeasuring()) {
            $cached->recordHit();

            return;
        }

        $this->hits[$cached->cache_key] = ($this->hits[$cached->cache_key] ?? 0) + 1;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $value
     * @return T
     */
    public function remember(string $key, Closure $value): mixed
    {
        if (! $this->isMeasuring()) {
            return $value();
        }

        if (! array_key_exists($key, $this->remembered)) {
            $this->remembered[$key] = $value();
        }

        return $this->remembered[$key];
    }

    public function assertMayAskProvider(): void
    {
        if (! $this->isMeasuring()) {
            return;
        }

        if ($this->providerDown || $this->outOfTime() || Cache::get(self::PROVIDER_DOWN_KEY) === true) {
            throw new RouteUnmeasurable;
        }
    }

    public function providerFailed(): void
    {
        $this->providerDown = true;

        if (! $this->outOfTime()) {
            Cache::put(self::PROVIDER_DOWN_KEY, true, (int) config('rafeeq.geo.provider_breaker_seconds'));
        }

        if ($this->isMeasuring()) {
            throw new RouteUnmeasurable;
        }
    }

    public function providerTimeout(float $seconds): float
    {
        if (! $this->isMeasuring() || $this->deadline === null) {
            return $seconds;
        }

        return max(0.1, min($seconds, $this->deadline - self::now()));
    }

    private function outOfTime(): bool
    {
        return $this->deadline !== null && self::now() >= $this->deadline;
    }

    private function flushHits(): void
    {
        $byCount = [];

        foreach ($this->hits as $key => $count) {
            $byCount[$count][] = $key;
        }

        $this->hits = [];

        foreach ($byCount as $count => $keys) {
            RouteCache::query()->whereKey($keys)->increment('hit_count', $count);
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
