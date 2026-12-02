<?php

use App\Domains\Identity\Enums\OtpStatus;
use App\Domains\Identity\Models\OtpChallenge;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::clear();

    config([
        'rafeeq.auth.otp.driver' => 'akedly',
        'services.akedly.base_url' => 'https://api.akedly.io',
        'services.akedly.api_key' => 'test-akedly-key',
        'services.akedly.pipeline_id' => 'test-pipeline',
    ]);
});

function akedlyOtpRequest(string $phone = '01012345678')
{
    return test()
        ->withHeader('X-Forwarded-For', '41.33.10.7')
        ->postJson('/api/v1/auth/otp/request', [
            'phone' => $phone,
            'device' => ['publicId' => 'dev-1', 'platform' => 'android'],
        ]);
}

/** The proof-of-work challenge, answered "none needed" (solving it is covered in the unit test). */
function akedlyNoChallenge(): array
{
    return ['api.akedly.io/api/v1.2/transactions/challenge*' => Http::response(['status' => 'success', 'data' => ['challengeRequired' => false]])];
}

function akedlyAccepts(): void
{
    Http::fake(akedlyNoChallenge() + [
        'api.akedly.io/api/v1.2/transactions/send' => Http::response([
            'status' => 'success',
            'data' => ['transactionID' => 'tx-main-1', 'transactionReqID' => 'tx-req-1', 'channels' => ['whatsapp'], 'otpLanguage' => 'ar'],
            'message' => 'OTP sent successfully',
        ]),
        'api.akedly.io/api/v1.2/transactions/verify' => fn (Request $request) => $request['otp'] === akedlySentCode()
            ? Http::response(['status' => 'success', 'data' => ['verified' => true]])
            : Http::response(['status' => 'error', 'code' => 'INVALID_OTP'], 403),
    ]);
}

function akedlySentCode(): string
{
    $send = collect(Http::recorded())->first(fn (array $pair) => str_ends_with($pair[0]->url(), '/transactions/send'));

    return (string) $send[0]['otp'];
}

function akedlyVerifyReports(): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/transactions/verify'))
        ->map(fn (array $pair) => ['reference' => $pair[0]['transactionReqID'], 'otp' => $pair[0]['otp']])
        ->values()
        ->all();
}

it('keeps the request contract and sends the code through Akedly with the caller IP', function () {
    akedlyAccepts();

    akedlyOtpRequest()
        ->assertStatus(202)
        ->assertJsonStructure(['data' => ['challengeId', 'expiresInSeconds', 'resendAvailableInSeconds', 'maskedPhone']])
        ->assertJsonMissingPath('data.providerReference');

    $challenge = OtpChallenge::sole();

    expect($challenge->provider_reference)->toBe('tx-req-1')
        ->and($challenge->toArray())->not->toHaveKey('provider_reference');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/transactions/send')
        && $request->hasHeader('x-end-user-ip', '41.33.10.7')
        && $request['verificationAddress'] === ['phoneNumber' => '+201012345678']
        && preg_match('/^\d{6}$/', (string) $request['otp']) === 1);
});

it('signs in with the code Akedly delivered and reports it to Akedly verify', function () {
    akedlyAccepts();

    $challengeId = akedlyOtpRequest()->json('data.challengeId');

    $this->postJson('/api/v1/auth/otp/verify', [
        'challengeId' => $challengeId,
        'code' => akedlySentCode(),
        'device' => ['publicId' => 'dev-1', 'platform' => 'android', 'appVersion' => '1.0.0'],
    ])->assertOk()->assertJsonPath('data.accountState', 'NEW_USER');

    expect(akedlyVerifyReports())->toBe([['reference' => 'tx-req-1', 'otp' => akedlySentCode()]]);
});

it('reports a wrong code too and still answers AUTH_OTP_INVALID', function () {
    akedlyAccepts();

    $challengeId = akedlyOtpRequest()->json('data.challengeId');
    $wrong = akedlySentCode() === '000000' ? '111111' : '000000';

    $this->postJson('/api/v1/auth/otp/verify', [
        'challengeId' => $challengeId,
        'code' => $wrong,
        'device' => ['publicId' => 'dev-1', 'platform' => 'android', 'appVersion' => '1.0.0'],
    ])->assertStatus(401)->assertJsonPath('error.code', 'AUTH_OTP_INVALID');

    expect(akedlyVerifyReports())->toBe([['reference' => 'tx-req-1', 'otp' => $wrong]]);
});

it('signs in even when Akedly verify is down, because our own check decides', function () {
    Http::fake(akedlyNoChallenge() + [
        'api.akedly.io/api/v1.2/transactions/send' => Http::response([
            'status' => 'success',
            'data' => ['transactionID' => 'tx-main-1', 'transactionReqID' => 'tx-req-1'],
        ]),
        'api.akedly.io/api/v1.2/transactions/verify' => fn () => throw new ConnectionException('Operation timed out'),
    ]);

    $challengeId = akedlyOtpRequest()->json('data.challengeId');

    $this->postJson('/api/v1/auth/otp/verify', [
        'challengeId' => $challengeId,
        'code' => akedlySentCode(),
        'device' => ['publicId' => 'dev-1', 'platform' => 'android', 'appVersion' => '1.0.0'],
    ])->assertOk();
});

it('answers TOO_MANY_REQUESTS with Retry-After when Akedly rate limits the number', function () {
    Http::fake(['api.akedly.io/*' => Http::response([
        'status' => 'error',
        'code' => 'RATE_LIMIT_PHONENUMBER_PERHOUR',
        'retryable' => true,
        'cooldownSeconds' => 1200,
    ], 429)]);

    akedlyOtpRequest()
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS')
        ->assertHeader('Retry-After', '1200');

    expect(OtpChallenge::where('status', OtpStatus::Pending->value)->count())->toBe(0);
});

it('answers AUTH_OTP_DELIVERY_FAILED and withdraws the challenge when Akedly fails', function (Closure $response) {
    Http::fake(['api.akedly.io/*' => $response]);

    akedlyOtpRequest()->assertStatus(503)->assertJsonPath('error.code', 'AUTH_OTP_DELIVERY_FAILED');

    expect(OtpChallenge::where('status', OtpStatus::Pending->value)->count())->toBe(0);
})->with([
    'circuit breaker' => [fn () => fn () => Http::response(['status' => 'error', 'code' => 'CIRCUIT_BREAKER_OPEN', 'cooldownSeconds' => 300], 503)],
    'server error' => [fn () => fn () => Http::response(['status' => 'error', 'code' => 'SEND_OTP_FAILED'], 500)],
    'bad key' => [fn () => fn () => Http::response(['status' => 'error', 'code' => 'INVALID_API_KEY'], 401)],
    'timeout' => [fn () => fn () => throw new ConnectionException('Operation timed out')],
]);

it('never texts the store-review number', function () {
    Http::fake();
    config(['rafeeq.auth.otp.review_phone' => '01099990000', 'rafeeq.auth.otp.review_code' => '246810']);

    akedlyOtpRequest('01099990000')->assertStatus(202);

    Http::assertNothingSent();
    expect(OtpChallenge::sole()->provider_reference)->toBeNull();
});

it('sends the development fixed code through Akedly on a staging server', function () {
    akedlyAccepts();
    config(['rafeeq.auth.otp.dev_fixed_code' => '123456']);

    akedlyOtpRequest()->assertStatus(202);

    expect(akedlySentCode())->toBe('123456');
});
