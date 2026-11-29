<?php

namespace App\Domains\Verification\Support;

use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\RateLimits;
use Illuminate\Support\Facades\RateLimiter;

final class DocumentReadLimit
{
    public static function assert(string $userId): void
    {
        if (! RateLimits::enabled()) {
            return;
        }

        $key = 'documents:read:'.$userId;

        if (RateLimiter::tooManyAttempts($key, (int) config('rafeeq.verification.document_reads_per_hour'))) {
            throw DomainException::retryAfter(ErrorCode::TooManyRequests, RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 3600);
    }
}
