<?php

namespace App\Http\Middleware;

use App\Domains\Card\Support\UserState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BumpUserStateOnWrite
{
    private const array QUIET_PATHS = ['api/v1/trips/*/location'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            || $response->getStatusCode() >= 400
            || $request->is(...self::QUIET_PATHS)) {
            return $response;
        }

        $user = $request->user();

        if ($user !== null) {
            UserState::bump([(string) $user->getAuthIdentifier()]);
        }

        return $response;
    }
}
