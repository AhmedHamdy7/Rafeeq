<?php

use App\Domains\Identity\Models\Device;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Contracts\PushSender;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\FcmPushSender;
use App\Domains\Notification\Support\LogPushSender;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Notification\Support\PushTokenRejected;
use App\Domains\Trip\Models\LiveActivity;
use App\Domains\Trip\Support\FcmLiveActivitySender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * FCM HTTP v1 (D-0023, Feature 03 files §8 / N-1).
 *
 * No network: every call is faked. What is pinned here is the contract with Google — a signed
 * service-account assertion swapped for a bearer token, one POST per message to the project's
 * `messages:send` — and what happens when FCM says a token is dead.
 */
beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);

    $this->credentials = tempnam(sys_get_temp_dir(), 'fcm');
    file_put_contents($this->credentials, json_encode([
        'type' => 'service_account',
        'project_id' => 'rafeeq-test',
        'client_email' => 'push@rafeeq-test.iam.gserviceaccount.com',
        'private_key' => $pem,
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]));

    $this->publicKey = openssl_pkey_get_details($key)['key'];
});

afterEach(function () {
    @unlink($this->credentials);
});

it('stays on the log transport unless a server chooses FCM', function () {
    expect(app(PushSender::class))->toBeInstanceOf(LogPushSender::class);

    config([
        'rafeeq.notifications.push_driver' => 'fcm',
        'services.fcm.credentials' => $this->credentials,
    ]);

    expect(app(PushSender::class))->toBeInstanceOf(FcmPushSender::class)
        ->and(app(PushSender::class)->delivers())->toBeTrue();
});

it('signs in as the service account and sends one message to the project', function () {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => Http::response(['name' => 'projects/rafeeq-test/messages/1']),
    ]);

    $sender = new FcmPushSender($this->credentials);

    $sender->send('device-token', 'Omar is on the way to you', 'You are the next pickup.', ['bookingId' => '01J']);
    $sender->send('device-token', 'Again', 'Body', []);

    $recorded = Http::recorded();

    // One token for both messages: it is cached, not minted per push.
    $tokenCalls = $recorded->filter(fn ($pair) => str_contains($pair[0]->url(), 'oauth2'));
    expect($tokenCalls)->toHaveCount(1);

    /** @var Request $auth */
    $auth = $tokenCalls->first()[0];
    [$header, $claims, $signature] = explode('.', $auth['assertion']);
    $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));
    $payload = json_decode($decode($claims), true);

    expect($auth['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer')
        ->and($payload['iss'])->toBe('push@rafeeq-test.iam.gserviceaccount.com')
        ->and($payload['scope'])->toBe('https://www.googleapis.com/auth/firebase.messaging')
        ->and(openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256))->toBe(1);

    // Read from the wire, as FCM reads it: the sender sends `data` as a JSON object.
    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://fcm.googleapis.com/v1/projects/rafeeq-test/messages:send'
            && $request->hasHeader('Authorization', 'Bearer ya29.token')
            && $body['message']['token'] === 'device-token'
            && $body['message']['notification']['title'] === 'Omar is on the way to you'
            && $body['message']['data']['bookingId'] === '01J';
    });
});

/**
 * 🔴 A dead token is forgotten, not retried: the app was uninstalled or the token rotated, and every
 * later message would fail the same way.
 */
it('forgets a token FCM says is no longer registered', function () {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token']),
        'fcm.googleapis.com/*' => Http::response(['error' => [
            'code' => 404,
            'status' => 'NOT_FOUND',
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
        ]], 404),
    ]);

    config([
        'rafeeq.notifications.push_driver' => 'fcm',
        'services.fcm.credentials' => $this->credentials,
    ]);

    $user = User::factory()->create();
    $device = Device::factory()->for($user)->create(['push_token' => 'dead-token']);

    Notifier::send($user, NotificationType::DriverArrived, params: ['name' => 'Omar']);

    $push = Notification::query()->where('user_id', $user->id)->where('channel', 'push')->sole();

    expect($push->failed_reason)->toBe('token_rejected')
        ->and($push->sent_at)->toBeNull()
        ->and($device->refresh()->push_token)->toBeNull();
});

/**
 * The ids alone cannot tell the app which screen a tap opens: every push carries its type too.
 */
it('tells the phone what kind of notification it is, next to the ids', function () {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token']),
        'fcm.googleapis.com/*' => Http::response(['name' => 'projects/rafeeq-test/messages/1']),
    ]);

    config([
        'rafeeq.notifications.push_driver' => 'fcm',
        'services.fcm.credentials' => $this->credentials,
    ]);

    $user = User::factory()->create();
    Device::factory()->for($user)->create(['push_token' => 'live-token']);

    Notifier::send($user, NotificationType::DriverArrived, params: ['name' => 'Omar'], data: ['tripId' => 't1']);

    $inbox = Notification::query()->where('user_id', $user->id)->where('channel', 'in_app')->sole();

    // The push also names the inbox row it belongs to, so a tap can mark that one read.
    Http::assertSent(function (Request $request) use ($inbox): bool {
        $data = json_decode($request->body(), true)['message']['data'] ?? [];

        return str_contains($request->url(), 'messages:send')
            && $data === [
                'tripId' => 't1',
                'type' => 'driver_arrived',
                'category' => NotificationType::DriverArrived->category()->value,
                'notificationId' => (string) $inbox?->id,
            ];
    });
});

it('reports any other refusal without the token in it', function () {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token']),
        'fcm.googleapis.com/*' => Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503),
    ]);

    try {
        (new FcmPushSender($this->credentials))->send('secret-device-token', 't', 'b', []);
        $thrown = null;
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    // Retryable, so not a rejected token — and the message carries the status, never the token.
    expect($thrown)->not->toBeNull()
        ->and($thrown)->not->toBeInstanceOf(PushTokenRejected::class)
        ->and($thrown->getMessage())->toBe('fcm_unavailable')
        ->and($thrown->getCode())->toBe(503);
});

/**
 * Railway and its like give a container no file of its own to put a key in, so the service-account
 * JSON can come in a variable instead: as is, or base64 of it.
 */
it('reads the service account from a variable, as JSON or base64 of it', function (bool $base64) {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => Http::response(['name' => 'projects/rafeeq-test/messages/1']),
    ]);

    $json = file_get_contents($this->credentials);

    config([
        'rafeeq.notifications.push_driver' => 'fcm',
        'services.fcm.credentials' => null,
        'services.fcm.credentials_json' => $base64 ? base64_encode($json) : $json,
    ]);

    app(PushSender::class)->send('device-token', 'Title', 'Body', ['bookingId' => 'b1']);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/rafeeq-test/messages:send'
        && $request['message']['token'] === 'device-token');
})->with(['raw JSON' => false, 'base64' => true]);

it('refuses a variable that is not a service account, without repeating it', function () {
    config([
        'rafeeq.notifications.push_driver' => 'fcm',
        'services.fcm.credentials_json' => 'not json and not base64 !!',
    ]);

    expect(fn () => app(PushSender::class))->toThrow(
        RuntimeException::class,
        'FIREBASE_CREDENTIALS_JSON is neither the service-account JSON nor base64 of it.',
    );
});

it('sets the iOS category on the pushes the app shows buttons on', function (array $data, ?string $category) {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => Http::response(['name' => 'projects/rafeeq-test/messages/1']),
    ]);

    (new FcmPushSender($this->credentials))->send('device-token', 'Title', 'Body', $data);

    Http::assertSent(function (Request $request) use ($category): bool {
        if (! str_contains($request->url(), 'fcm.googleapis.com')) {
            return false;
        }

        $aps = json_decode($request->body(), true)['message']['apns']['payload']['aps'];

        return ($aps['category'] ?? null) === $category && $aps['sound'] === 'default';
    });
})->with([
    'evening check' => [['type' => 'evening_check'], 'evening_check'],
    'pickup suggested' => [['type' => 'pickup_suggested'], 'pickup_suggested'],
    'seat offered' => [['type' => 'seat_offered'], 'seat_offered'],
    'leave now' => [['type' => 'leave_now'], 'leave_now'],
    'driver running late' => [['type' => 'driver_running_late'], 'driver_running_late'],
    'leave now driver' => [['type' => 'leave_now_driver'], 'leave_now_driver'],
    'time change received' => [['type' => 'time_change_received', 'changeProposalId' => '01J'], 'time_change_received'],
    'time change reminder' => [['type' => 'time_change_reminder', 'changeProposalId' => '01J'], 'time_change_reminder'],
    'a request that fits' => [['type' => 'seat_requested', 'fits' => '1', 'seatRequestId' => '01J'], 'seat_requested'],
    'a request that does not fit' => [['type' => 'seat_requested', 'fits' => '0', 'seatRequestId' => '01J'], null],
    'a push without buttons' => [['type' => 'drive_tomorrow'], null],
]);

it('sends an iOS live activity to the device’s FCM token, with the activity token under apns', function () {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => Http::response(['name' => 'projects/rafeeq-test/messages/1']),
    ]);

    $activity = LiveActivity::factory()->create(['platform' => 'ios', 'push_token' => 'apns-activity-token', 'fcm_token' => 'fcm-device-token']);
    $sender = new FcmLiveActivitySender(new FcmPushSender($this->credentials));

    $sender->send($activity, ['phase' => 'to_pickup'], false);

    Http::assertSent(function (Request $request): bool {
        $message = json_decode($request->body(), true)['message'] ?? null;

        return $message !== null
            && $message['token'] === 'fcm-device-token'
            && $message['apns']['live_activity_token'] === 'apns-activity-token'
            && $message['apns']['payload']['aps']['event'] === 'update'
            && $message['apns']['payload']['aps']['content-state']['phase'] === 'to_pickup';
    });

    Http::fake();
    $activity->forceFill(['fcm_token' => null])->save();
    $sender->send($activity->refresh(), ['phase' => 'to_pickup'], false);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com'));
});
