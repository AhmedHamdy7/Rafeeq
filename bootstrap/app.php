<?php

use App\Http\Middleware\AggregateEtag;
use App\Http\Middleware\BumpUserStateOnWrite;
use App\Http\Middleware\EnforceMinimumAppVersion;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureAdminMfaIsConfirmed;
use App\Http\Middleware\EnsureAdminSessionIsFresh;
use App\Http\Middleware\EnsureProfileIsComplete;
use App\Http\Middleware\EnsureTestingApiIsOn;
use App\Http\Middleware\Idempotent;
use App\Http\Middleware\InjectTestingFaults;
use App\Http\Middleware\RequiresVerification;
use App\Http\Middleware\SetLocaleFromHeader;
use App\Http\Responses\ApiExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    /*
     * 🔒 Channel authorisation for the live trip, and the guard matters: `auth:sanctum`,
     * because the mobile app holds a bearer token and not a session cookie. Left on the
     * default web guard, every subscription attempt from the app would be rejected as a
     * guest — and the failure would look like a broken WebSocket rather than a wrong guard.
     *
     * Registered here rather than through `withRouting(channels: ...)`, which takes no
     * middleware: doing both would register the same channels twice.
     */
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        attributes: ['middleware' => ['auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * 🔴 Trust the platform's proxy headers. Found when the admin dashboard's stylesheet
         * silently stopped loading on a hosted deploy, and the stylesheet was the least of it.
         *
         * TLS terminates at the edge (Railway, Fly, a local nginx on a VM), so the request reaches
         * PHP over plain HTTP with `X-Forwarded-Proto: https`. Laravel trusts no proxy by default,
         * so it concluded the request was insecure, and three things followed:
         *
         *   1. `asset()` and `url()` generated `http://` links. On an `https://` page the browser
         *      blocks those as mixed content — which is why the CSS vanished with no error. The
         *      same applies to the **live-share link** a passenger sends a relative, which is
         *      generated from `url()` and has to be openable.
         *   2. 🔒 `$request->ip()` returned the PROXY's address for every visitor on earth. The
         *      public `/s/{token}` page is rate-limited per IP, so its limit was being shared by
         *      everybody — one busy viewer could lock the page for all of them. The same value is
         *      hashed into `admin_actions.ip_hash`, where "which address did this come from" is
         *      the question the column exists to answer.
         *   3. `SESSION_SECURE_COOKIE=true` plus a request believed to be insecure is how sign-in
         *      fails with nothing in the log.
         *
         * `'*'` trusts whatever sent the headers, and that is correct HERE because the application
         * is only ever reachable THROUGH a proxy: inside a container the platform's edge is the
         * only route in, and on the VM setup nginx and php-fpm talk over the loopback. If php-fpm
         * is ever exposed directly, this must become the proxy's real address — otherwise anyone
         * can spoof their own IP, and the two privacy-relevant uses above are what they would be
         * spoofing.
         */
        $middleware->trustProxies(at: '*');

        $middleware->api(append: [
            SetLocaleFromHeader::class,
            // After the locale, so the 426 reads in her language. Acts only when the app sends
            // X-App-Platform and X-App-Version — see the class.
            EnforceMinimumAppVersion::class,
            InjectTestingFaults::class,
            BumpUserStateOnWrite::class,
        ]);

        /*
         * Where an unauthenticated visitor is sent — and, for everything that is not
         * an admin page, deliberately nowhere.
         *
         * Laravel's default points at a route named `login`, which this application
         * does not have: the dashboard's is `admin.login`. Without this, a signed-out
         * visitor opening any dashboard URL got a 500 from the URL generator instead of
         * the sign-in page — the very first thing such a visitor would hit.
         *
         * `null` for every other path is what keeps the API an API: returning null
         * makes `Authenticate` throw, which `ApiExceptionHandler` renders as the
         * standard 401 envelope. A redirect there would answer a missing token with
         * HTML.
         */
        $middleware->redirectGuestsTo(
            // `admin` as well as `admin/*`: the dashboard's landing URL is the bare path.
            fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.login') : null,
        );

        /*
         * Where a SIGNED-IN visitor is sent when they open a guest-only page (the sign-in
         * page). Laravel's default is `/`, the bare root — which linked back to the sign-in
         * page, so a signed-in admin pressing "Dashboard" went round in a circle and never
         * arrived anywhere. Staff go to their home page instead.
         */
        $middleware->redirectUsersTo(fn () => route('admin.home'));

        // Opt-in, never global: the routes a suspended or half-registered
        // person still needs (see their own status, sign out, revoke a
        // stolen device) must stay reachable, so these are applied per
        // route group in routes/api.php rather than to everything.
        $middleware->alias([
            'account.active' => EnsureAccountIsActive::class,
            'profile.complete' => EnsureProfileIsComplete::class,
            // `verified:government_id,selfie` — the gate half of the
            // pendingIntent pattern. Its refusal names the missing levels so
            // the app can send the person to verify and bring them back.
            'verified' => RequiresVerification::class,
            'testing.api' => EnsureTestingApiIsOn::class,

            // The admin dashboard's two session guards (decision D4, Chapter 12
            // §Security). Applied per route group in routes/web.php.
            'admin.mfa' => EnsureAdminMfaIsConfirmed::class,
            'admin.fresh' => EnsureAdminSessionIsFresh::class,
            'etag.aggregate' => AggregateEtag::class,
            'idempotent' => Idempotent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiExceptionHandler::register($exceptions);
    })->create();
