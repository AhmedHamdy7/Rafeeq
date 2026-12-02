<?php

namespace App\Domains\Identity\Support;

use App\Domains\Admin\Support\SettingsCatalogue;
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
    /** Leading hex zeros: 5 is about a million hashes (well under a second); 6 would be ~16×. */
    private const int MAX_DIFFICULTY = 5;

    /** A hard stop on the search, far past what difficulty 5 needs on average. */
    private const int MAX_NONCE = 50_000_000;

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
        /** `auto` (Akedly picks: WhatsApp, then SMS), `sms` or `whatsapp`. */
        private readonly string $channel = 'auto',
    ) {}

    /** Akedly refuses a forced channel with these when the integration or account does not allow it. */
    private const array CHANNEL_REFUSED = ['channel_choice_not_enabled', 'channel_not_eligible'];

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
            // Staff choose on the dashboard (Settings → Sign-in); the shipped default otherwise.
            channel: (string) (SettingsCatalogue::text('auth.otp.channel') ?? config('rafeeq.auth.otp.channel', 'auto')),
        );
    }

    public function send(PhoneNumber $phone, string $code, OtpPurpose $purpose, ?string $endUserIp = null): ?string
    {
        $channel = in_array($this->channel, ['sms', 'whatsapp'], true) ? $this->channel : null;

        return $this->attempt($phone, $code, $endUserIp, $channel);
    }

    /**
     * One send. A forced channel Akedly will not take is retried once with no channel, so a
     * dashboard choice the Akedly account does not allow can never stop sign-in — it only logs.
     */
    private function attempt(PhoneNumber $phone, string $code, ?string $endUserIp, ?string $channel): ?string
    {
        $powSolution = $this->solveChallenge();

        $request = Http::acceptJson()->asJson()->timeout($this->timeoutSeconds);

        if ($endUserIp !== null && $endUserIp !== '') {
            $request = $request->withHeaders(['x-end-user-ip' => $endUserIp]);
        }

        $response = $request->post($this->baseUrl.'/api/v1.2/transactions/send', array_filter([
            'APIKey' => $this->apiKey,
            'pipelineID' => $this->pipelineId,
            'verificationAddress' => ['phoneNumber' => $phone->e164],
            'otp' => $code,
            'otpLanguage' => $this->otpLanguage,
            'channel' => $channel,
            'powSolution' => $powSolution,
        ], fn ($value) => $value !== null));

        if ($response->successful() && $response->json('status') === 'success') {
            $reference = $response->json('data.transactionReqID');

            return is_string($reference) && $reference !== '' ? $reference : null;
        }

        if ($channel !== null && in_array($response->json('code'), self::CHANNEL_REFUSED, true)) {
            Log::warning('[akedly] the chosen code channel is not allowed for this integration; sent automatically instead', [
                'channel' => $channel,
                'code' => $response->json('code'),
            ]);

            // A proof-of-work solution is spent by one send, so the retry solves a fresh one.
            return $this->attempt($phone, $code, $endUserIp, null);
        }

        $this->refuse($response);
    }

    /**
     * Akedly Shield's proof-of-work, solved here on the server.
     *
     * Some integrations have proof-of-work "Always on" in the Akedly dashboard, with no switch to
     * turn it off, and then every send without a solution is refused (POW_SOLUTION_MISSING).
     * Akedly's SDKs solve it on the phone; this backend solves it instead, so the app needs no
     * Shield SDK. Bot protection then rests on our own OTP limits (per number and per IP).
     *
     * GET /transactions/challenge → {challengeRequired, challenge, difficulty, challengeToken}.
     * A solution is the integer nonce for which sha256("{challenge}:{nonce}") in hex starts with
     * `difficulty` zeros. Each extra zero is about 16× the work, so a difficulty past
     * MAX_DIFFICULTY (an integration under attack with automatic scaling) is refused rather than
     * left to hang the request. A solution is spent by one send; every send fetches a new one.
     *
     * @return array{challengeToken: string, nonce: int}|null null when the integration asks for none
     */
    private function solveChallenge(): ?array
    {
        $response = Http::acceptJson()
            ->timeout($this->timeoutSeconds)
            ->get($this->baseUrl.'/api/v1.2/transactions/challenge', [
                'APIKey' => $this->apiKey,
                'pipelineID' => $this->pipelineId,
            ]);

        if (! $response->successful()) {
            $this->refuse($response);
        }

        // Only an explicit `true` asks for work; anything else sends as before.
        if ($response->json('data.challengeRequired') !== true) {
            return null;
        }

        $challenge = $response->json('data.challenge');
        $token = $response->json('data.challengeToken');
        $difficulty = $response->json('data.difficulty');

        if (! is_string($challenge) || ! is_string($token) || ! is_numeric($difficulty)) {
            Log::error('[akedly] challenge came back without a challenge, token or difficulty');

            throw new RuntimeException('Akedly sent an unreadable proof-of-work challenge.');
        }

        $difficulty = (int) $difficulty;

        if ($difficulty > self::MAX_DIFFICULTY) {
            Log::error('[akedly] proof-of-work difficulty too high to solve on the server', ['difficulty' => $difficulty]);

            throw new RuntimeException("Akedly asked for proof-of-work difficulty {$difficulty}.");
        }

        $prefix = str_repeat('0', max(0, $difficulty));

        for ($nonce = 0; $nonce < self::MAX_NONCE; $nonce++) {
            if (str_starts_with(hash('sha256', $challenge.':'.$nonce), $prefix)) {
                return ['challengeToken' => $token, 'nonce' => $nonce];
            }
        }

        throw new RuntimeException('No proof-of-work solution found within the search limit.');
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
