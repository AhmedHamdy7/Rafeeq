<?php

namespace App\Http\Middleware;

use App\Domains\Card\Support\NextBoundary;
use App\Domains\Card\Support\UserState;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class AggregateEtag
{
    public function __construct(private NextBoundary $boundary) {}

    public function handle(Request $request, Closure $next, string $surface): Response
    {
        $user = $request->user();

        if ($user === null || ! $request->isMethod('GET')) {
            return $next($request);
        }

        $version = UserState::version((string) $user->getAuthIdentifier());
        $date = CarbonImmutable::now((string) config('rafeeq.home.etag_timezone'))->toDateString();
        $key = "etag:{$surface}:{$user->getAuthIdentifier()}:{$version}:{$date}";

        $known = Cache::get($key);
        $known = is_numeric($known) ? (int) $known : null;

        if ($known !== null && $known > CarbonImmutable::now()->getTimestamp()) {
            $etag = self::etag($version, $date, $known);

            if (self::matches($request, $etag)) {
                return self::notModified($etag);
            }
        }

        $this->boundary->reset();
        $this->boundary->offer(CarbonImmutable::now((string) config('rafeeq.home.etag_timezone'))->addDay()->startOfDay());
        $this->boundary->offer(CarbonImmutable::now()->addSeconds(max(1, (int) config('rafeeq.home.etag_max_age_seconds'))));

        $response = $next($request);

        if (! $response->isSuccessful()) {
            return $response;
        }

        $at = $this->boundary->at()?->getTimestamp() ?? CarbonImmutable::now()->addMinute()->getTimestamp();
        $etag = self::etag($version, $date, $at);

        Cache::put($key, $at, CarbonImmutable::createFromTimestamp($at));

        if (self::matches($request, $etag)) {
            return self::notModified($etag);
        }

        $response->headers->set('ETag', $etag);
        $response->headers->set('Cache-Control', 'private, no-cache');

        return $response;
    }

    public static function etag(int $version, string $date, int $boundary): string
    {
        return '"'.hash('xxh128', "{$version}|{$date}|{$boundary}").'"';
    }

    private static function matches(Request $request, string $etag): bool
    {
        $header = (string) $request->headers->get('If-None-Match', '');

        if ($header === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            if (trim(str_replace('W/', '', trim($candidate))) === $etag) {
                return true;
            }
        }

        return false;
    }

    private static function notModified(string $etag): Response
    {
        return response('', 304, ['ETag' => $etag, 'Cache-Control' => 'private, no-cache']);
    }
}
