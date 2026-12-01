<?php

use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\Artisan;

/**
 * The OpenAPI document is a deliverable the external Flutter team builds
 * against (RAFEEQ_MASTER_PLAN.md §15.4/§18), which makes it code — and it
 * gets tested like code.
 *
 * What these guard is drift: the document is generated from the routes,
 * FormRequests and attributes, so it stays correct only as long as nothing
 * silently stops describing a real behaviour. An endpoint that gains a
 * failure mode without documenting it is a contract regression even though
 * no test of the endpoint itself would notice.
 */
function openApiDocument(): array
{
    static $document = null;

    if ($document !== null) {
        return $document;
    }

    $path = storage_path('framework/testing/openapi-test.json');

    Artisan::call('scramble:export', ['--path' => $path]);

    expect(file_exists($path))->toBeTrue('scramble:export produced no document');

    return $document = json_decode(file_get_contents($path), associative: true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Every `ErrorCode` the entry points and the Action layer can actually
 * refuse with. Read from source because that is the thing that changes: a
 * new `DomainException::of(ErrorCode::X)` must show up in the contract, and
 * the only way to notice it did not is to look at where they are thrown.
 *
 * @return array<int, string>
 */
function thrownErrorCodes(): array
{
    $sources = [
        ...glob(__DIR__.'/../../app/Domains/*/Actions/*.php'),
        /*
         * 🔴 `Support/` as well, and this was a real gap. `ImageSanitiser` and `DocumentIntake`
         * both throw — they are what refuse an unreadable file, a failed virus scan and an image
         * too large to open — and none of it was in scope here, so a code thrown from a Support
         * class could reach a client without ever entering the contract. Found when
         * DOCUMENT_DIMENSIONS_TOO_LARGE was added and nothing asked for it.
         */
        ...glob(__DIR__.'/../../app/Domains/*/Support/*.php'),
        ...glob(__DIR__.'/../../app/Http/Controllers/Api/V1/*/*.php'),
    ];

    /*
     * The Admin domain is excluded, and the reason is decision D4: the dashboard is
     * Livewire with no API layer, so its Actions are unreachable from `/v1` by design
     * and their error codes have no endpoint to be documented on. Including them would
     * make this test demand that the admin surface be published — the opposite of what
     * `ScreenApiMapTest` enforces.
     *
     * Everything else stays in scope. A NEW domain added here is in scope by default,
     * which is the direction that matters.
     */
    $sources = array_filter(
        $sources,
        fn (string $file) => ! str_contains(str_replace('\\', '/', $file), '/Domains/Admin/'),
    );

    $codes = [];

    foreach ($sources as $file) {
        preg_match_all('/ErrorCode::(\w+)/', (string) file_get_contents($file), $matches);

        foreach ($matches[1] as $case) {
            $codes[] = constant(ErrorCode::class.'::'.$case)->value;
        }
    }

    return array_values(array_unique($codes));
}

/**
 * @return array<int, array<string, mixed>>
 */
function openApiOperations(): array
{
    $operations = [];

    foreach (openApiDocument()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $operations[strtoupper($method).' '.$path] = $operation;
        }
    }

    return $operations;
}

it('generates a document describing every /v1 route', function () {
    $documented = array_keys(openApiOperations());

    // Asserted as a complete set, not a subset: an endpoint that quietly
    // stops being documented is exactly the failure this catches.
    expect($documented)->toEqualCanonicalizing([
        'POST /v1/auth/otp/request',
        'POST /v1/auth/otp/verify',
        'POST /v1/auth/session/refresh',
        'GET /v1/auth/me',
        'POST /v1/auth/logout',
        'GET /v1/account/devices',
        'DELETE /v1/account/devices/{device}/session',
        'GET /v1/account/deletion',
        'DELETE /v1/account',
        'GET /v1/bookings/{booking}/cancel-preview',
        'PATCH /v1/bookings/{booking}/pickup-note',
        'PATCH /v1/account/devices/current/security',
        'GET /v1/account/consents',
        'POST /v1/account/consents',
        'PUT /v1/account/profile/basic',
        'POST /v1/account/initial-role',
        // Adding driving to a passenger account later (F1-7, F2-10).
        'POST /v1/account/capabilities/driver',
        'GET /v1/account/onboarding-state',
        'PATCH /v1/account/preferences',
        'GET /v1/account/comfort-preferences',
        'PATCH /v1/account/comfort-preferences',
        'GET /v1/account/stats',
        // Texts staff write on the dashboard's Content page (help, support, terms, guidelines).
        'GET /v1/content/{key}',
        'GET /v1/support/contact',
        // App versions page: update prompts, public.
        'GET /v1/app/version',
        // Support chat: the member writes, staff answer from the dashboard.
        'GET /v1/support/chat',
        'POST /v1/support/chat/messages',
        'POST /v1/support/chat/read',

        /*
         * Her own reliability standing and every event behind it (Feature 03 v5). No parameter for
         * whose: the number is a judgement, and a judgement about somebody else is not something a
         * member may look up.
         */
        'GET /v1/account/reliability',
        'GET /v1/account/ride-rules',
        'PUT /v1/account/ride-rules',
        'POST /v1/account/reliability/events/{event}/appeal',
        'POST /v1/account/reliability/events/{event}/evidence',
        'POST /v1/account/reliability/groups/{groupId}/appeal',
        'POST /v1/account/reliability/groups/{groupId}/evidence',
        'POST /v1/account/suspension/appeal',
        'GET /v1/account/warnings',
        'POST /v1/account/warnings/{warning}/dispute',
        'GET /v1/users/{user}/public-profile',
        'GET /v1/users/{user}/avatar',
        'GET /v1/account/verifications',
        'GET /v1/account/verifications/documents/{document}',
        'POST /v1/account/verifications/organization',
        'POST /v1/account/verifications/{type}/documents',
        'POST /v1/account/verifications/{type}/submit',
        'GET /v1/driver/eligibility',
        'GET /v1/driver/verification',
        'GET /v1/driver/application',
        'POST /v1/driver/application',
        'PUT /v1/driver/application/licence',
        'POST /v1/driver/application/submit',
        'DELETE /v1/driver/application',
        'GET /v1/driver/vehicles',
        'POST /v1/driver/vehicles',
        'PATCH /v1/driver/vehicles/{vehicle}',
        'PATCH /v1/notifications/preferences',
        'PATCH /v1/notifications/read',
        'DELETE /v1/notifications',
        'POST /v1/bookings/{booking}/messages',
        'POST /v1/bookings/{booking}/typing',
        'POST /v1/seat-requests/{seatRequest}/messages',
        'POST /v1/seat-requests/{seatRequest}/typing',
        'POST /v1/messages/{message}/report',
        'POST /v1/driver/vehicles/{vehicle}/activate',
        'POST /v1/driver/vehicles/{vehicle}/documents',
        'GET /v1/places',
        'GET /v1/places/suggestions',
        'GET /v1/commutes',
        'POST /v1/commutes',
        'GET /v1/commutes/{commute}',
        'PATCH /v1/commute-demands/{demand}',
        'PATCH /v1/commutes/{commute}',
        'DELETE /v1/commutes/{commute}',
        'PUT /v1/commutes/{commute}/route',
        'PUT /v1/commutes/{commute}/schedule',
        'GET /v1/commutes/options',
        'GET /v1/commutes/{commute}/route-preview',
        'POST /v1/commutes/{commute}/publish',
        'POST /v1/commutes/{commute}/pause',
        'GET /v1/commutes/{commute}/pause-preview',
        'GET /v1/commutes/{commute}/delete-preview',
        'GET /v1/commutes/{commute}/upcoming-days',
        'GET /v1/commutes/{commute}/days/{date}/cancel-preview',
        'POST /v1/commutes/{commute}/days/{date}/cancel',
        'POST /v1/commutes/{commute}/resume',
        'POST /v1/commutes/{commute}/duplicate',
        'PATCH /v1/commutes/{commute}/auto-book',
        // The automatic seat price, read-only (P-1); it replaced `price-suggestion`.
        'GET /v1/commutes/{commute}/price',
        // C-9: the fee pausing, deleting or replacing the car would cost.
        'GET /v1/home',
        'GET /v1/driver/home',
        'GET /v1/trips/{trip}',
        'POST /v1/trips/{trip}/start',
        'POST /v1/trips/{trip}/status',
        'POST /v1/trips/{trip}/cancel-active',
        'POST /v1/trips/{trip}/complete',
        'GET /v1/trips/{trip}/attendance',
        'POST /v1/trips/{trip}/check-in',
        'POST /v1/trips/{trip}/no-show',
        'POST /v1/bookings/{booking}/dispute',
        'POST /v1/bookings/{booking}/attendance',
        'POST /v1/bookings/{booking}/skip',
        'GET /v1/bookings/{booking}/end-early-preview',
        'POST /v1/bookings/{booking}/unpaid-report',
        'POST /v1/bookings/{booking}/live-activity',
        'DELETE /v1/bookings/{booking}/live-activity',
        'GET /v1/driver/trips/{trip}/plan',
        'POST /v1/trips/{trip}/live-activity',
        'DELETE /v1/trips/{trip}/live-activity',
        'GET /v1/trips/{trip}/running-late-preview',
        'POST /v1/trips/{trip}/running-late',
        'GET /v1/trips/{trip}/cash',
        'POST /v1/trips/{trip}/cash',
        'POST /v1/trips/{trip}/wait-timers/{booking}/extend',
        'GET /v1/chat/quick-replies',
        'POST /v1/testing/attendance/evening-check/run',
        'POST /v1/testing/trips/{trip}/leave-reminders/run',
        'POST /v1/testing/clock/plate-day',
        'POST /v1/testing/debt/entries/{entry}/appeal/decide',

        /*
         * The three ends of a shared journey (Feature 03 v5): one passenger set down while the run
         * carries on, a passenger's safety exit, and the driver saying she is still on the road.
         */
        'POST /v1/bookings/{booking}/end-early',
        'POST /v1/bookings/{booking}/exit-without-fee',
        'POST /v1/bookings/{booking}/seen',
        // TRIP-20: her answer to "Did you ask to get off here?"
        'POST /v1/bookings/{booking}/early-drop',
        'POST /v1/trips/{trip}/drop-off',
        'POST /v1/trips/{trip}/still-driving',
        'PATCH /v1/trips/{trip}/receive-requests',
        'GET /v1/trips/{trip}/wait-timers',
        'POST /v1/trips/{trip}/wait-timers',
        'POST /v1/trips/{trip}/location',
        'GET /v1/trips/{trip}/location',
        'POST /v1/sos',
        'POST /v1/sos/{sos}/cancel',
        'GET /v1/safety/emergency-contacts',
        'POST /v1/safety/emergency-contacts',
        'PATCH /v1/safety/emergency-contacts/{contact}',
        'DELETE /v1/safety/emergency-contacts/{contact}',
        'PUT /v1/safety/auto-share',
        'GET /v1/safety/blocked-users',
        'GET /v1/safety/blocked-users/preview',
        'POST /v1/safety/blocked-users',
        'DELETE /v1/safety/blocked-users/{user}',
        /*
         * Share Live Trip — the authenticated side only. The page a contact opens is `GET /s/{token}`
         * on the WEB router, and it must never appear in this document: it is a page for a person,
         * and listing it in the API contract would invite a client to call it with a token it
         * invented.
         */
        'POST /v1/trips/{trip}/live-share',
        'GET /v1/safety/live-shares',
        'POST /v1/testing/driver/approve',
        'DELETE /v1/testing/account',
        'POST /v1/testing/trips/{trip}/departure',
        'POST /v1/testing/trips/{trip}/position',
        'POST /v1/testing/undo/{token}/expire',
        'POST /v1/testing/places/build-popular',
        'POST /v1/undo/{token}',
        'POST /v1/testing/driver/vehicles/{vehicle}/approve',
        'POST /v1/testing/driver/vehicles/{vehicle}/reject',
        'POST /v1/testing/debt/payments/{payment}/confirm',
        'POST /v1/testing/debt/payments/{payment}/reject',
        'POST /v1/testing/debt/deadline',
        'POST /v1/testing/debt/age',
        'POST /v1/testing/trips/{trip}/wait-timers/expire',
        'POST /v1/testing/driver/suspend',
        'POST /v1/testing/driver/reinstate',
        'POST /v1/testing/driver/documents/{key}/expiry',
        'POST /v1/testing/bookings/{booking}/age',
        'POST /v1/testing/jobs/{name}/run',
        'POST /v1/testing/attendance',
        'POST /v1/testing/reliability/appeals/{appeal}/decide',
        'POST /v1/testing/reliability/reset',
        'POST /v1/testing/seat-offers/{offer}/close',
        'POST /v1/testing/seat-offers/{offer}/widen-now',
        'POST /v1/testing/commute-demands/{demand}/expire',
        'POST /v1/testing/notifications',
        'POST /v1/testing/account/suspension/appeal/decide',
        'POST /v1/testing/account/suspension/age',
        'POST /v1/testing/account/ban',
        'POST /v1/testing/bookings/{booking}/rating-prompt',
        'GET /v1/testing/rating-prompt',
        'POST /v1/testing/realtime/account-banned',
        'GET /v1/testing/safety/auto-share/messages',
        'GET /v1/testing/safety/contact-messages',
        'POST /v1/testing/bookings/{booking}/dispute/decide',
        'POST /v1/testing/incidents/{incident}/decide',
        'POST /v1/testing/incidents/{incident}/age',
        'POST /v1/testing/reliability/events/{event}/age',
        'POST /v1/testing/reliability/events',
        'POST /v1/testing/ratings/reports/{report}/decide',
        'DELETE /v1/testing/driver/vehicles/{vehicle}',
        'POST /v1/testing/faults',
        'GET /v1/testing/faults',
        'DELETE /v1/testing/faults',
        'POST /v1/testing/rate-limit',
        'POST /v1/testing/session/revoke',
        'PUT /v1/testing/content/{key}',
        'DELETE /v1/testing/content/{key}',
        'POST /v1/testing/push',
        'POST /v1/testing/reset',
        'POST /v1/testing/seed/past-bookings',
        'POST /v1/testing/seat-requests/{seatRequest}/age',
        'POST /v1/testing/debt/seed',
        'POST /v1/testing/credits',
        'POST /v1/testing/bookings/{booking}/fields',
        'POST /v1/testing/trips/{trip}/location/age',
        'POST /v1/testing/change-proposals/{proposal}/deadline',
        'POST /v1/testing/change-proposals/{proposal}/effective',
        'POST /v1/testing/seat-requests/{seatRequest}/close',
        'POST /v1/testing/seat-requests/{seatRequest}/expire-now',
        'PATCH /v1/testing/account/fields',
        'POST /v1/testing/commutes/linked-pair',
        'POST /v1/testing/commutes/{commute}/pause/apply-now',
        'GET /v1/testing/push-log',
        'POST /v1/testing/trips/{trip}/cancel-by-platform',
        'POST /v1/testing/pickup-requests/{pickupRequest}/expire',
        'POST /v1/testing/driver/application/state',
        'POST /v1/testing/driver/blocker',
        'DELETE /v1/testing/driver/blocker',
        'POST /v1/testing/otp/expire',
        'POST /v1/testing/otp/unlock',
        'POST /v1/testing/faults/by-phone',
        'GET /v1/testing/faults/by-phone',
        'DELETE /v1/testing/faults/by-phone',
        'POST /v1/testing/payments/instapay',
        'DELETE /v1/safety/live-shares/{share}',
        // Ratings (Phase 10). Nothing here returns somebody else's rating — see RatingController.
        'GET /v1/ratings/pending',
        'GET /v1/ratings/mine',
        'POST /v1/bookings/{booking}/rating',
        'POST /v1/bookings/{booking}/rating-prompt/dismiss',
        'PATCH /v1/ratings/{rating}',
        // Reviews: keyed on the commute, never on a user id — no payload in this API returns one.
        'GET /v1/commutes/{commute}/reviews',
        'GET /v1/ratings/about-me',
        'GET /v1/ratings/tags',
        'POST /v1/ratings/{rating}/report',
        'GET /v1/incidents',
        'GET /v1/incidents/{incident}',
        'POST /v1/incidents',
        'GET /v1/incidents/{incident}/evidence',
        'POST /v1/incidents/{incident}/evidence',
        // HISTORY-10 — appealing the decision on a report.
        'POST /v1/incidents/{incident}/appeal',
        'GET /v1/search/commutes',
        'GET /v1/search/commutes/browse',
        'GET /v1/commute-demands',
        'GET /v1/commute-demands/{demand}',
        'POST /v1/commute-demands',
        'DELETE /v1/commute-demands/{demand}',
        'GET /v1/matches',
        'POST /v1/matches/{match}/opened',
        'GET /v1/saved-searches',
        'POST /v1/saved-searches',
        'DELETE /v1/saved-searches/{search}',
        'GET /v1/me/recent-searches',
        'GET /v1/me/places',
        'GET /v1/driver/profile',
        'GET /v1/driver/onboarding-summary',
        'GET /v1/driver/vehicles/{vehicle}',
        'GET /v1/driver/vehicles/{vehicle}/seat-plan',
        'POST /v1/bookings/{booking}/seat-move/decline',
        'GET /v1/commutes/{commute}/road-demand',
        'GET /v1/commutes/{commute}/road-pickups',
        'GET /v1/driver/trips-riders-need',
        'GET /v1/driver/trips-riders-need/{clusterKey}',
        'POST /v1/driver/trips-riders-need/{clusterKey}/draft',
        'POST /v1/testing/demand/build-trips',
        'GET /v1/account/record',
        'GET /v1/account/photo',
        'POST /v1/account/photo',
        'DELETE /v1/account/photo',
        'POST /v1/account/phone/change',
        'POST /v1/account/phone/verify',
        'POST /v1/me/places',
        'PATCH /v1/me/places/{place}',
        'DELETE /v1/me/places/{place}',
        'GET /v1/places/popular',
        'GET /v1/rides/overview',
        'GET /v1/search/commutes/preview',
        'DELETE /v1/me/recent-searches',
        // DISCOVER — removing one recent search, and the passenger's commute detail.
        'DELETE /v1/me/recent-searches/{search}',
        'GET /v1/commutes/{commute}/public',

        // Phase 7 — seat requests, bookings and groups (Chapter 6, §889).
        'POST /v1/commutes/{commute}/seat-requests',
        'GET /v1/seat-offers',
        'GET /v1/seat-offers/{offer}',
        'POST /v1/seat-offers/groups/{group}/accept',
        'POST /v1/seat-offers/groups/{group}/decline',
        'POST /v1/seat-offers/{offer}/accept',
        'POST /v1/seat-offers/{offer}/decline',
        'GET /v1/seat-requests',
        'GET /v1/seat-requests/{seatRequest}',
        'PATCH /v1/seat-requests/{seatRequest}',
        'PATCH /v1/seat-requests/{seatRequest}/availability',
        'DELETE /v1/seat-requests/{seatRequest}',
        'DELETE /v1/seat-requests/{seatRequest}/waitlist/{weekday}',
        'GET /v1/my-bookings',
        'GET /v1/bookings/{booking}/messages',
        'GET /v1/seat-requests/{seatRequest}/messages',
        'GET /v1/notifications',
        'GET /v1/notifications/preferences',
        'GET /v1/bookings/{booking}',
        'GET /v1/bookings/{booking}/alternatives',
        'GET /v1/bookings/{booking}/call',
        'PATCH /v1/bookings/{booking}/cancel',
        'GET /v1/driver/seat-requests',
        'GET /v1/driver/seat-requests/{seatRequest}',
        'GET /v1/driver/seat-requests/{seatRequest}/counteroffer-options',
        'GET /v1/driver/seat-offers',
        'GET /v1/driver/commutes/{commute}/waitlist/by-day',
        'DELETE /v1/driver/waitlist/{seatRequest}',
        'POST /v1/driver/seat-requests/{seatRequest}/approve',
        'POST /v1/driver/seat-requests/{seatRequest}/reject',
        'POST /v1/driver/seat-request-groups/{group}/approve',
        'POST /v1/driver/seat-request-groups/{group}/reject',
        'POST /v1/seat-requests/{seatRequest}/counteroffer/keep',
        'POST /v1/seat-requests/{seatRequest}/seen',
        'GET /v1/driver/bookings',
        // C-5: the driver removing one passenger, with the fee by notice.
        'GET /v1/driver/commutes/{commute}/swaps/preview',
        'POST /v1/driver/commutes/{commute}/swaps',
        'POST /v1/testing/swaps/{swap}/age',
        'GET /v1/driver/trips',
        'GET /v1/driver/earnings',
        'GET /v1/driver/drives',
        'GET /v1/driver/drives/today',
        'GET /v1/driver/drives/week',
        'PATCH /v1/driver/commutes/{commute}/seats',
        /*
         * The money. Her debt to RAFEEQ, its weekly statement and "I paid" (PAY-08 → PAY-17), and
         * the group's week. Online capture, payouts and refunds still wait on a provider.
         */
        'GET /v1/account/debt',
        'GET /v1/account/debt/statements',
        'POST /v1/account/debt/payments',
        // A driver's appeal against one of his fees (SAFE-11).
        'POST /v1/account/debt/entries/{entry}/appeal',
        'POST /v1/unpaid-rides/{unpaidRide}/paid',
        'GET /v1/groups/{group}/statement',

        'POST /v1/commutes/{commute}/pickup-preview',
        'POST /v1/commutes/{commute}/dropoff-preview',
        'POST /v1/driver/seat-requests/{seatRequest}/waitlist',

        /*
         * The driver's third answer and the passenger's answer back (v5 §2). A structured exchange
         * rather than a conversation, because "chat is not consent".
         */
        'POST /v1/driver/seat-requests/{seatRequest}/counteroffer',
        'POST /v1/seat-requests/{seatRequest}/counteroffer/accept',
        'POST /v1/seat-requests/{seatRequest}/counteroffer/decline',

        /*
         * Her waiting list, and v5's named exception to the automatic fan-out: on resume the driver
         * chooses who to offer seats to, and may take back an offer nobody has accepted.
         */
        'DELETE /v1/driver/seat-offers/{offer}',

        /*
         * Her map: the ordered stops she drives, and what a pending request would add to them.
         * Driver-only — the payload is a list of other women's front doors and workplaces.
         */
        'GET /v1/driver/commute-occurrences/{trip}/navigation-route',
        'GET /v1/driver/seat-requests/{seatRequest}/route-preview',

        /*
         * The only path by which a published commute's departure or advertised stops change, and
         * only with every affected passenger's explicit yes (v5 §6).
         */
        'GET /v1/driver/commutes/{commute}/change-proposals/preview',
        'POST /v1/driver/commutes/{commute}/change-proposals',
        'GET /v1/driver/change-proposals',
        'DELETE /v1/driver/change-proposals/{proposal}',
        'GET /v1/change-proposals',
        'GET /v1/change-proposals/{proposal}',
        'POST /v1/change-proposals/{proposal}/respond',

        'POST /v1/seat-requests/{seatRequest}/pickup-request',
        'POST /v1/groups/{group}/pickup-request',
        'GET /v1/pickup-requests',
        'POST /v1/pickup-requests/{pickupRequest}/accept-alternative',
        'POST /v1/pickup-requests/{pickupRequest}/keep-current',
        'GET /v1/driver/pickup-requests',
        'POST /v1/driver/pickup-requests/{pickupRequest}/approve',
        'POST /v1/driver/pickup-requests/{pickupRequest}/suggest-alternative',
        'POST /v1/driver/pickup-requests/{pickupRequest}/reject',

        'GET /v1/groups',
        'GET /v1/groups/{group}',
        'GET /v1/groups/{group}/members',
        'GET /v1/groups/{group}/leave-preview',
        'POST /v1/groups/{group}/leave',
        'GET /v1/groups/{group}/absences',
        'POST /v1/groups/{group}/absences',
        'DELETE /v1/groups/{group}/absences/{absence}',
    ]);
});

it('carries the API identity the mobile team needs', function () {
    $document = openApiDocument();

    expect($document['info']['title'])->toBe('YuGo API')
        ->and($document['info']['version'])->toBe('1.0.0')
        // The envelope, the localisation header and the single-use refresh
        // rule are the three things a client gets wrong without being told.
        ->and($document['info']['description'])->toContain('meta')
        ->and($document['info']['description'])->toContain('Accept-Language')
        ->and($document['info']['description'])->toContain('Retry-After')
        ->and(array_column($document['servers'], 'description'))->toEqualCanonicalizing(['Local', 'Staging']);
});

/**
 * `ApiResponse::success()` drops the key entirely when there is no pagination
 * metadata, so a client model that requires it would fail to parse every
 * response we currently send.
 */
it('describes meta as optional and never as a required null', function () {
    $checked = 0;

    foreach (openApiOperations() as $name => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            $schema = $response['content']['application/json']['schema'] ?? null;

            if ($schema === null || ! array_key_exists('meta', $schema['properties'] ?? [])) {
                continue;
            }

            $checked++;

            // `toContain` is variadic and takes no message, so the check is
            // written as a boolean to keep the operation name in the failure.
            expect(in_array('meta', $schema['required'] ?? [], true))
                ->toBeFalse("{$name} {$status} lists meta as required")
                ->and($schema['properties']['meta']['type'])
                ->toEqualCanonicalizing(['object', 'null'], "{$name} {$status}");
        }
    }

    expect($checked)->toBeGreaterThan(0, 'no success response mentioned meta — the assertion above proved nothing');
});

it('describes the error envelope for every failure it documents', function () {
    foreach (openApiOperations() as $name => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            if ((int) $status < 400) {
                continue;
            }

            $schema = $response['content']['application/json']['schema'];

            expect($schema['required'])->toEqualCanonicalizing(['success', 'error'], "{$name} {$status}")
                ->and($schema['properties']['error']['required'])->toEqualCanonicalizing(['code', 'message', 'fields'])
                // A client switches on the code, so the codes reachable at
                // this status have to be enumerated, not left to prose.
                ->and($schema['properties']['error']['properties']['code']['enum'])->not->toBeEmpty("{$name} {$status}");
        }
    }
});

it('documents every error code the Actions and controllers can throw', function () {
    $documented = [];

    foreach (openApiOperations() as $operation) {
        foreach ($operation['responses'] as $status => $response) {
            $enum = $response['content']['application/json']['schema']['properties']['error']['properties']['code']['enum'] ?? [];
            $documented = [...$documented, ...$enum];
        }
    }

    $undocumented = array_diff(thrownErrorCodes(), array_unique($documented));

    expect($undocumented)->toBeEmpty(
        'These codes can be thrown but appear in no documented response. Add them to the '
        .'endpoint\'s #[ApiErrors] attribute: '.implode(', ', $undocumented)
    );
});

it('puts every documented code at the status its catalogue entry declares', function () {
    foreach (openApiOperations() as $name => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            $enum = $response['content']['application/json']['schema']['properties']['error']['properties']['code']['enum'] ?? [];

            foreach ($enum as $value) {
                expect(ErrorCode::from($value)->defaultStatus())
                    ->toBe((int) $status, "{$name}: {$value} documented under {$status}");
            }
        }
    }
});

it('always tells a rate-limited client when to come back', function () {
    foreach (openApiOperations() as $name => $operation) {
        if (! isset($operation['responses'][429])) {
            continue;
        }

        // `toHaveKey` takes the expected VALUE second, so the message has to
        // be named — passing it positionally would assert the value instead.
        expect($operation['responses'][429]['headers'] ?? [])
            ->toHaveKey('Retry-After', message: "{$name} returns 429 without Retry-After");
    }
});

/**
 * A document that marks a protected endpoint as public is worse than no
 * document: it invites a client to call it without a token and treat the 401
 * as a bug. The requirement is derived from route middleware, so this test
 * is really checking that derivation still holds.
 */
it('marks public endpoints as public and everything else as bearer-protected', function () {
    $document = openApiDocument();

    expect($document['security'])->toBe([['bearerAuth' => []]])
        ->and($document['components']['securitySchemes']['bearerAuth']['scheme'])->toBe('bearer');

    $public = ['POST /v1/auth/otp/request', 'POST /v1/auth/otp/verify', 'POST /v1/auth/session/refresh', 'GET /v1/content/{key}', 'GET /v1/app/version', 'POST /v1/testing/otp/expire', 'POST /v1/testing/otp/unlock', 'POST /v1/testing/faults/by-phone', 'GET /v1/testing/faults/by-phone', 'DELETE /v1/testing/faults/by-phone'];

    foreach (openApiOperations() as $name => $operation) {
        if (in_array($name, $public, true)) {
            expect($operation['security'] ?? null)->toBe([], "{$name} should require no credential");

            continue;
        }

        // Absent means "inherit the document-level bearerAuth requirement".
        expect($operation)->not->toHaveKey('security', message: "{$name} should require a bearer token");
    }
});

it('never documents the admin dashboard or any non-API route', function () {
    foreach (array_keys(openApiDocument()['paths']) as $path) {
        expect($path)->toStartWith('/v1/');
    }
});

/**
 * A field described as "an array of something" is a field the mobile team has
 * to guess at, and a guess about a payload is a runtime crash waiting for the
 * first unusual value.
 *
 * Asserted against the PUBLISHED document rather than through the generator's
 * own `--fail-on-unknown` flag: that flag validates the internal type tree
 * before serialisation and reports types here that come out perfectly well
 * typed, so wiring it in would mean living with a check that cries wolf. This
 * looks at the artifact the team actually consumes.
 */
it('describes every field concretely, with no untyped holes', function () {
    $holes = [];

    $walk = function (mixed $schema, string $path) use (&$walk, &$holes): void {
        if (! is_array($schema)) {
            return;
        }

        $describesItself = array_intersect_key($schema, array_flip(
            ['type', '$ref', 'allOf', 'anyOf', 'oneOf', 'enum', 'const'],
        )) !== [];

        if (! $describesItself) {
            $holes[] = $path;
        }

        if (array_key_exists('items', $schema)) {
            $walk($schema['items'], "{$path}/items");
        }

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $walk($property, "{$path}/{$name}");
        }

        if (is_array($schema['additionalProperties'] ?? null)) {
            $walk($schema['additionalProperties'], "{$path}/*");
        }
    };

    foreach (openApiOperations() as $name => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            if (isset($response['content']['application/json']['schema'])) {
                $walk($response['content']['application/json']['schema'], "{$name} {$status}");
            }
        }
    }

    foreach (openApiDocument()['components']['schemas'] ?? [] as $schemaName => $schema) {
        $walk($schema, "components/{$schemaName}");
    }

    expect($holes)->toBeEmpty('Untyped schema nodes: '.implode(', ', $holes));
});
