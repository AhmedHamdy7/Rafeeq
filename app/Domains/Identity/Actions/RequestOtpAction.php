<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Contracts\OtpSender;
use App\Domains\Identity\Enums\OtpPurpose;
use App\Domains\Identity\Enums\OtpStatus;
use App\Domains\Identity\Enums\SecurityEventType;
use App\Domains\Identity\Models\OtpChallenge;
use App\Domains\Identity\Support\AuthSettings;
use App\Domains\Identity\Support\OtpLock;
use App\Domains\Identity\Support\SecurityLog;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\RateLimits;
use App\Domains\Shared\ValueObjects\PhoneNumber;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Issues a one-time code for a phone number.
 *
 * The single most important property of this Action is what it does NOT do:
 * it never looks at the `users` table. There is no branch, no extra query,
 * and no different response for a number that has an account versus one
 * that does not — which is what makes the identical reply in scenario D
 * true rather than merely intended. Account state is decided only after the
 * caller proves control of the phone, in VerifyOtpAction.
 */
final readonly class RequestOtpAction
{
    public function __construct(private OtpSender $sender) {}

    /**
     * @return array{challenge: OtpChallenge, expiresInSeconds: int, resendAvailableInSeconds: int, maskedPhone: string}
     */
    public function execute(
        PhoneNumber $phone,
        OtpPurpose $purpose,
        ?string $ip = null,
        ?string $devicePublicId = null,
    ): array {
        $this->assertWithinRateLimits($phone, $ip);

        // AUTH-08: three wrong codes lock the number for this purpose; a new code would
        // restart the guessing, so none is sent until the lock runs out.
        OtpLock::assertNotLocked($phone, $purpose);

        $previous = $this->activeChallengeFor($phone, $purpose);

        if ($previous !== null) {
            $this->assertResendAllowed($previous);
        }

        // Scenario E: a late-arriving SMS must not work. Every earlier
        // pending challenge for this phone+purpose dies the moment a new one
        // is issued, so exactly one code is ever live.
        OtpChallenge::query()
            ->where('phone_e164', $phone->e164)
            ->where('purpose', $purpose->value)
            ->where('status', OtpStatus::Pending->value)
            ->update(['status' => OtpStatus::Expired->value]);

        $review = $this->reviewCodeFor($phone);

        $code = $review ?? $this->generateCode();

        $challenge = OtpChallenge::create([
            'phone_e164' => $phone->e164,
            'purpose' => $purpose->value,
            // Hashed, never stored or returned in the clear — the response
            // carries a challenge id only (Chapter 2 §23.1).
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addSeconds(AuthSettings::otpTtlSeconds()),
            'max_attempts' => AuthSettings::otpMaxAttempts(),
            'device_fingerprint_hash' => $devicePublicId === null ? null : hash('sha256', $devicePublicId),
            'ip_hash' => SecurityLog::hashIp($ip),
        ]);

        // `resend_count` is carried across the chain, not reset per row:
        // otherwise "request a new code" would reset the abuse counter and
        // the cap would never be reached.
        $challenge->forceFill(['resend_count' => ($previous?->resend_count ?? -1) + 1])->save();

        // The review number is not a real person's phone: an SMS to it would only cost money and
        // hand the code to whoever owns that number later.
        if ($review === null) {
            $this->deliver($phone, $code, $purpose, $challenge, $ip);
        } else {
            SecurityLog::record(SecurityEventType::ReviewOtpIssued, metadata: [
                'phone' => SecurityLog::maskPhone($phone),
            ]);
        }

        SecurityLog::record(SecurityEventType::OtpRequested, metadata: [
            'purpose' => $purpose->value,
            'phone' => SecurityLog::maskPhone($phone),
            'resend_count' => $challenge->resend_count,
        ]);

        return [
            'challenge' => $challenge,
            'expiresInSeconds' => AuthSettings::otpTtlSeconds(),
            'resendAvailableInSeconds' => AuthSettings::otpResendCooldownSeconds(),
            'maskedPhone' => $phone->masked(),
        ];
    }

    /**
     * Two independent budgets: one protects a person from SMS harassment,
     * the other stops one source from spraying many numbers. Both are
     * consumed before delivery, so a caller cannot dodge the limit by
     * causing the provider to fail.
     */
    private function assertWithinRateLimits(PhoneNumber $phone, ?string $ip): void
    {
        if (! RateLimits::enabled()) {
            return;
        }

        $phoneKey = 'otp:phone:'.hash('sha256', $phone->e164);

        if (RateLimiter::tooManyAttempts($phoneKey, AuthSettings::otpRequestsPerPhonePerHour())) {
            $this->refuseRateLimited($phoneKey, $phone, 'phone');
        }

        $ipKey = $ip === null ? null : 'otp:ip:'.SecurityLog::hashIp($ip);

        if ($ipKey !== null && RateLimiter::tooManyAttempts($ipKey, AuthSettings::otpRequestsPerIpPerHour())) {
            $this->refuseRateLimited($ipKey, $phone, 'ip');
        }

        RateLimiter::hit($phoneKey, 3600);

        if ($ipKey !== null) {
            RateLimiter::hit($ipKey, 3600);
        }
    }

    private function refuseRateLimited(string $key, PhoneNumber $phone, string $axis): never
    {
        SecurityLog::record(SecurityEventType::OtpRateLimited, metadata: [
            'axis' => $axis,
            'phone' => SecurityLog::maskPhone($phone),
        ]);

        throw DomainException::retryAfter(
            ErrorCode::TooManyRequests,
            RateLimiter::availableIn($key),
        );
    }

    /**
     * Chapter 2 §12: a resend cooldown and a hard cap on resends. The
     * cooldown is measured from when the live code was issued, so holding
     * the button down cannot spray messages.
     */
    private function assertResendAllowed(OtpChallenge $previous): void
    {
        if (! RateLimits::enabled()) {
            return;
        }

        $cooldownEndsAt = $previous->created_at->addSeconds(AuthSettings::otpResendCooldownSeconds());

        if ($cooldownEndsAt->isFuture()) {
            throw DomainException::retryAfter(
                ErrorCode::OtpResendCooldown,
                (int) ceil(now()->diffInSeconds($cooldownEndsAt, absolute: true)),
            );
        }

        if ($previous->resend_count >= AuthSettings::otpMaxResends()) {
            throw DomainException::retryAfter(
                ErrorCode::OtpMaxResends,
                (int) ceil(now()->diffInSeconds($previous->expires_at, absolute: true)),
            );
        }
    }

    /**
     * "Active" means still LIVE, not merely still marked pending: nothing
     * flips a row to `expired` when its clock runs out — only issuing a
     * replacement or attempting a verification does. Without the
     * `expires_at` check, a chain of resends would never reset, and someone
     * who requested a few codes and never typed one would be held at the
     * resend cap permanently, with only the hourly limiter able to forgive
     * them — which it could not, because it is never reached.
     */
    private function activeChallengeFor(PhoneNumber $phone, OtpPurpose $purpose): ?OtpChallenge
    {
        return OtpChallenge::query()
            ->where('phone_e164', $phone->e164)
            ->where('purpose', $purpose->value)
            ->where('status', OtpStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();
    }

    /**
     * Scenario I: never claim a code was sent when it was not. If delivery
     * fails the challenge is withdrawn, so the person is not left staring
     * at an OTP screen waiting for a message that will never arrive.
     */
    private function deliver(PhoneNumber $phone, string $code, OtpPurpose $purpose, OtpChallenge $challenge, ?string $ip): void
    {
        try {
            $reference = $this->sender->send($phone, $code, $purpose, $ip);
        } catch (\Throwable $e) {
            $challenge->forceFill(['status' => OtpStatus::Expired->value])->save();

            if ($e instanceof DomainException) {
                throw $e;
            }

            throw DomainException::of(ErrorCode::OtpDeliveryFailed, previous: $e);
        }

        if ($reference !== null) {
            $challenge->forceFill(['provider_reference' => $reference])->save();
        }
    }

    /**
     * `random_int` is the CSPRNG; `rand`/`mt_rand` are predictable from a
     * handful of observed codes. Zero-padded so every code has the full
     * length — "0" as a first digit must not shorten it.
     */
    private function generateCode(): string
    {
        $length = AuthSettings::otpLength();

        if (($fixed = $this->developmentFixedCode($length)) !== null) {
            return $fixed;
        }

        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }

    /**
     * The store-review sign-in (F1-1): the one configured number always gets the one configured
     * code, so an Apple or Google reviewer can sign into the production app.
     *
     * 🔴 Allowed in production on purpose — that is where reviewers are — and kept safe by being
     * as narrow as it can be: one exact number, compared after normalisation so `010…` and
     * `+2010…` are the same; the rate limits and the resend cooldown above have already run; the
     * attempt cap on verify is untouched; and every use is a warning plus a security event, so an
     * operator reading either cannot miss that it is on.
     */
    private function reviewCodeFor(PhoneNumber $phone): ?string
    {
        $reviewCode = null;

        foreach ($this->fixedCodePairs() as [$reviewPhone, $code]) {
            if ($phone->equals(PhoneNumber::fromRaw($reviewPhone))) {
                $reviewCode = $code;
                break;
            }
        }

        if ($reviewCode === null) {
            return null;
        }

        $length = AuthSettings::otpLength();

        // Same reason as the dev code: a wrong length is issued and then refused at verify, with
        // nothing anywhere saying why the reviewer cannot get in.
        if (! preg_match('/^\d{'.$length.'}$/', $reviewCode)) {
            throw new RuntimeException(
                "rafeeq.auth.otp.review_code must be exactly {$length} digits to match auth.otp.length."
            );
        }

        Log::warning('[review] store-review OTP issued for the review number', [
            'phone' => SecurityLog::maskPhone($phone),
        ]);

        return $reviewCode;
    }

    private function fixedCodePairs(): array
    {
        $pairs = [];

        $reviewPhone = (string) config('rafeeq.auth.otp.review_phone');
        $reviewCode = (string) config('rafeeq.auth.otp.review_code');

        if ($reviewPhone !== '' && $reviewCode !== '') {
            $pairs[] = [$reviewPhone, $reviewCode];
        }

        foreach (explode(',', (string) config('rafeeq.auth.otp.fixed_codes')) as $entry) {
            $parts = array_map('trim', explode(':', $entry, 2));

            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                $pairs[] = $parts;
            }
        }

        return $pairs;
    }

    /**
     * A fixed code, for a shared server that has no SMS provider yet.
     *
     * 🔴 Why it exists: the only transport writes the code to a log, and an external team
     * working against a deployed instance cannot read a log. Without this they reach the OTP
     * screen and stop — so the real choice is between a fixed code on a staging box and the
     * team being blocked entirely.
     *
     * 🔒 The guard is on the ENVIRONMENT, not on the config value, for the same reason
     * `LogOtpSender` refuses to run in production: config is exactly what a wrong deploy gets
     * wrong. A `RAFEEQ_DEV_OTP_CODE` left in a production `.env` by mistake does nothing at
     * all — which is the only version of this feature worth having.
     *
     * Logged as a warning every time it is used, because a server where every code is `123456`
     * is a server anybody can sign into as anybody, and that fact should be impossible to
     * forget while reading its logs.
     */
    private function developmentFixedCode(int $length): ?string
    {
        $fixed = config('rafeeq.auth.otp.dev_fixed_code');

        if ($fixed === null || $fixed === '') {
            return null;
        }

        /*
         * 🔒 The refusal, and it is deliberately absolute rather than "ignore it in
         * production". A fixed OTP reaching production would mean every account on the
         * platform is accessible to anybody who read the repository — so a deploy that
         * somehow has both production and this value set must fail loudly, not quietly do
         * the safe thing. Quietly doing the safe thing is how it stays configured.
         */
        if (app()->isProduction()) {
            throw new RuntimeException(
                'rafeeq.auth.otp.dev_fixed_code is set in production. A fixed OTP would make '
                .'every account signable into by anybody. Remove RAFEEQ_DEV_OTP_CODE.'
            );
        }

        $fixed = (string) $fixed;

        /*
         * Wrong length is a misconfiguration that would otherwise present as "nobody can sign
         * in and there is no error anywhere": the code is issued fine, and then verification
         * rejects it because the request rule demands exactly `otpLength()` digits.
         */
        if (! preg_match('/^\d{'.$length.'}$/', $fixed)) {
            throw new RuntimeException(
                "rafeeq.auth.otp.dev_fixed_code must be exactly {$length} digits to match "
                .'auth.otp.length. Anything else is issued and then refused at verification, '
                .'with nothing reporting why.'
            );
        }

        Log::warning('[dev] fixed OTP code in use — every code on this instance is the same', [
            'environment' => app()->environment(),
        ]);

        return $fixed;
    }
}
