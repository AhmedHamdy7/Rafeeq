<?php

use App\Domains\Identity\Enums\OtpPurpose;
use App\Domains\Identity\Support\AkedlyOtpSender;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

function akedlySender(): AkedlyOtpSender
{
    return new AkedlyOtpSender(
        baseUrl: 'https://api.akedly.io',
        apiKey: 'test-akedly-key',
        pipelineId: 'test-pipeline',
    );
}

function akedlySent(array $data = []): array
{
    return [
        'status' => 'success',
        'data' => $data + [
            'otpLanguage' => 'ar',
            'transactionID' => 'tx-main-1',
            'transactionReqID' => 'tx-req-1',
            'channels' => ['whatsapp'],
            'expiresAt' => '2026-12-02T12:03:00.000Z',
        ],
        'message' => 'OTP sent successfully',
    ];
}

it('sends our own code to the Headless send endpoint with the end user IP and returns the request id', function () {
    Http::fake(['api.akedly.io/api/v1.2/transactions/send' => Http::response(akedlySent())]);

    $reference = akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '482913', OtpPurpose::Authentication, '41.33.10.7');

    expect($reference)->toBe('tx-req-1');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://api.akedly.io/api/v1.2/transactions/send'
        && $request->hasHeader('x-end-user-ip', '41.33.10.7')
        && $request['APIKey'] === 'test-akedly-key'
        && $request['pipelineID'] === 'test-pipeline'
        && $request['verificationAddress'] === ['phoneNumber' => '+201012345678']
        && $request['otp'] === '482913'
        && $request['otpLanguage'] === 'ar'
        && ! isset($request['powSolution']));
});

it('leaves the IP header out when the caller has no IP', function () {
    Http::fake(['api.akedly.io/*' => Http::response(akedlySent())]);

    akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '482913', OtpPurpose::Authentication);

    Http::assertSent(fn (Request $request) => ! $request->hasHeader('x-end-user-ip'));
});

it('returns no reference when Akedly gives no request id', function () {
    Http::fake(['api.akedly.io/*' => Http::response(akedlySent(['transactionReqID' => null]))]);

    expect(akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '482913', OtpPurpose::Authentication))->toBeNull();
});

it('turns an Akedly rate limit into TOO_MANY_REQUESTS with its cooldown', function (array $body, string $retryAfter) {
    Http::fake(['api.akedly.io/*' => Http::response($body, 429)]);

    expect(fn () => akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '482913', OtpPurpose::Authentication, '41.33.10.7'))
        ->toThrow(fn (DomainException $e) => expect($e->errorCode)->toBe(ErrorCode::TooManyRequests)
            ->and($e->headers['Retry-After'])->toBe($retryAfter));
})->with([
    'per phone' => [[
        'status' => 'error',
        'code' => 'RATE_LIMIT_PHONENUMBER_PERMINUTE',
        'message' => 'Rate limit exceeded for phoneNumber per minute',
        'retryable' => true,
        'retryAfter' => '2026-03-25T12:00:47.000Z',
        'cooldownSeconds' => 47,
    ], '47'],
    'identity blocked' => [[
        'status' => 'error',
        'code' => 'IDENTITY_TEMPORARILY_BLOCKED',
        'retryable' => false,
        'cooldownSeconds' => 3600,
    ], '3600'],
    'no timing' => [['status' => 'error', 'code' => 'RATE_LIMIT_PIPELINE_ABUSE'], '60'],
]);

it('throws a delivery failure without the code or the key when Akedly refuses or is down', function (int $status, string $code) {
    Http::fake(['api.akedly.io/*' => Http::response(['status' => 'error', 'code' => $code, 'message' => 'x'], $status)]);

    expect(fn () => akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '987654', OtpPurpose::Authentication))
        ->toThrow(fn (RuntimeException $e) => expect($e->getMessage())
            ->toContain((string) $status)
            ->toContain($code)
            ->not->toContain('987654')
            ->not->toContain('test-akedly-key'));
})->with([
    'circuit breaker' => [503, 'CIRCUIT_BREAKER_OPEN'],
    'server error' => [500, 'SEND_OTP_FAILED'],
    'bad key' => [401, 'INVALID_API_KEY'],
    'proof of work turned on' => [400, 'POW_SOLUTION_MISSING'],
]);

it('logs a misconfigured integration as an error', function () {
    Log::spy();
    Http::fake(['api.akedly.io/*' => Http::response(['status' => 'error', 'code' => 'PIPELINE_INACTIVE'], 403)]);

    try {
        akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '987654', OtpPurpose::Authentication);
    } catch (RuntimeException) {
    }

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $context['code'] === 'PIPELINE_INACTIVE')->once();
});

it('lets a timeout surface as a connection failure', function () {
    Http::fake(['api.akedly.io/*' => fn () => throw new ConnectionException('Operation timed out')]);

    expect(fn () => akedlySender()->send(PhoneNumber::fromRaw('01012345678'), '482913', OtpPurpose::Authentication))
        ->toThrow(ConnectionException::class);
});

it('reports an entered code to the verify endpoint', function () {
    Http::fake(['api.akedly.io/*' => Http::response(['status' => 'success', 'data' => ['verified' => true]])]);

    akedlySender()->reportAttempt('tx-req-1', '482913');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.akedly.io/api/v1.2/transactions/verify'
        && $request['transactionReqID'] === 'tx-req-1'
        && $request['otp'] === '482913'
        && ! isset($request['APIKey']));
});

it('never throws while reporting, whatever Akedly answers', function (Closure $response) {
    Log::spy();
    Http::fake(['api.akedly.io/*' => $response]);

    akedlySender()->reportAttempt('tx-req-1', '482913');

    Log::shouldNotHaveReceived('error');
})->with([
    'wrong code' => [fn () => fn () => Http::response(['status' => 'error', 'code' => 'INVALID_OTP'], 403)],
    'expired' => [fn () => fn () => Http::response(['status' => 'error', 'code' => 'TRANSACTION_EXPIRED'], 410)],
    'down' => [fn () => fn () => Http::response(['status' => 'error', 'code' => 'VERIFY_OTP_FAILED'], 500)],
    'timeout' => [fn () => fn () => throw new ConnectionException('Operation timed out')],
]);

it('refuses to be built without a key and an integration id', function (string $missing, string $env) {
    config([
        'services.akedly.api_key' => 'k',
        'services.akedly.pipeline_id' => 'p',
        "services.akedly.{$missing}" => null,
    ]);

    expect(fn () => AkedlyOtpSender::fromConfig())->toThrow(RuntimeException::class, $env);
})->with([
    ['api_key', 'AKEDLY_API_KEY'],
    ['pipeline_id', 'AKEDLY_PIPELINE_ID'],
]);
