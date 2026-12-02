<?php

namespace App\Domains\Identity\Support;

use App\Domains\Identity\Contracts\OtpSender;
use App\Domains\Identity\Contracts\ReportsOtpAttempts;
use App\Domains\Identity\Enums\OtpPurpose;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\PhoneNumber;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class AkedlyOtpSender implements OtpSender, ReportsOtpAttempts
{
    private const array MISCONFIGURED = [
        'INVALID_API_KEY',
        'API_KEY_SCOPE_DENIED',
        'PIPELINE_OWNERSHIP_MISMATCH',
        'INVALID_API_VERSION',
        'PIPELINE_INACTIVE',
        'UTILITY_PIPELINE_ON_OTP_ENDPOINT',
        'PIPELINE_NOT_FOUND',
        'POW_SOLUTION_MISSING',
        'TURNSTILE_TOKEN_MISSING',
        'INVALID_OTP_LANGUAGE',
        'BILLING_FAILED',
    ];

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $pipelineId,
        private readonly string $otpLanguage = 'ar',
        private readonly int $timeoutSeconds = 10,
    ) {}

    public static function fromConfig(): self
    {
        $config = (array) config('services.akedly');

        foreach (['api_key' => 'AKEDLY_API_KEY', 'pipeline_id' => 'AKEDLY_PIPELINE_ID'] as $key => $env) {
            if ((string) ($config[$key] ?? '') === '') {
                throw new RuntimeException("RAFEEQ_OTP_DRIVER=akedly needs {$env}.");
            }
        }

        return new self(
            baseUrl: rtrim((string) ($config['base_url'] ?? 'https://api.akedly.io'), '/'),
            apiKey: (string) $config['api_key'],
            pipelineId: (string) $config['pipeline_id'],
            otpLanguage: (string) ($config['otp_language'] ?? 'ar'),
            timeoutSeconds: (int) ($config['timeout_seconds'] ?? 10),
        );
    }

    public function send(PhoneNumber $phone, string $code, OtpPurpose $purpose, ?string $endUserIp = null): ?string
    {
        $request = Http::acceptJson()->asJson()->timeout($this->timeoutSeconds);

        if ($endUserIp !== null && $endUserIp !== '') {
            $request = $request->withHeaders(['x-end-user-ip' => $endUserIp]);
        }

        $response = $request->post($this->baseUrl.'/api/v1.2/transactions/send', [
            'APIKey' => $this->apiKey,
            'pipelineID' => $this->pipelineId,
            'verificationAddress' => ['phoneNumber' => $phone->e164],
            'otp' => $code,
            'otpLanguage' => $this->otpLanguage,
        ]);

        if ($response->successful() && $response->json('status') === 'success') {
            $reference = $response->json('data.transactionReqID');

            return is_string($reference) && $reference !== '' ? $reference : null;
        }

        $this->refuse($response);
    }

    public function reportAttempt(string $reference, string $code): void
    {
        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout($this->timeoutSeconds)
                ->post($this->baseUrl.'/api/v1.2/transactions/verify', [
                    'transactionReqID' => $reference,
                    'otp' => $code,
                ]);
        } catch (Throwable $e) {
            Log::warning('[akedly] verify report did not reach Akedly', ['error' => $e::class]);

            return;
        }

        $errorCode = $response->json('code');

        if ($response->successful() || in_array($errorCode, ['INVALID_OTP', 'TRANSACTION_EXPIRED', 'ALREADY_VERIFIED', 'MAX_ATTEMPTS_EXCEEDED'], true)) {
            return;
        }

        Log::warning('[akedly] verify report refused', [
            'status' => $response->status(),
            'code' => is_string($errorCode) ? $errorCode : null,
        ]);
    }

    private function refuse(Response $response): never
    {
        $errorCode = $response->json('code');
        $errorCode = is_string($errorCode) ? $errorCode : null;

        if ($response->status() === 429) {
            Log::warning('[akedly] send rate limited', ['code' => $errorCode]);

            throw DomainException::retryAfter(ErrorCode::TooManyRequests, $this->cooldownSeconds($response));
        }

        $context = ['status' => $response->status(), 'code' => $errorCode];

        if ($errorCode !== null && in_array($errorCode, self::MISCONFIGURED, true)) {
            Log::error('[akedly] send refused: the integration or key needs fixing in the Akedly dashboard', $context);
        } else {
            Log::warning('[akedly] send failed', $context);
        }

        throw new RuntimeException("Akedly refused the OTP send (HTTP {$response->status()}, ".($errorCode ?? 'no code').').');
    }

    private function cooldownSeconds(Response $response): int
    {
        $cooldown = $response->json('cooldownSeconds');

        if (is_numeric($cooldown)) {
            return max(1, (int) ceil((float) $cooldown));
        }

        $retryAfter = $response->json('retryAfter');

        if (is_string($retryAfter)) {
            try {
                return max(1, (int) ceil(now()->diffInSeconds($retryAfter, absolute: true)));
            } catch (Throwable) {
                return 60;
            }
        }

        return 60;
    }
}
