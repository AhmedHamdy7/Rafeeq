<?php

namespace App\Domains\Identity\Enums;

/**
 * The audit trail Chapter 2 §27 requires ("security events are logged").
 * Typed rather than free strings so the admin dashboard and any future
 * risk-scoring query can rely on a closed set, and so a typo cannot create
 * an event nobody ever looks for.
 */
enum SecurityEventType: string
{
    case OtpRequested = 'otp_requested';
    case OtpVerified = 'otp_verified';
    case OtpFailed = 'otp_failed';
    case OtpRateLimited = 'otp_rate_limited';
    // F1-1: the store-review number was given its fixed code.
    case ReviewOtpIssued = 'review_otp_issued';
    case LoginSuccess = 'login_success';
    case AccountCreated = 'account_created';
    // F1-4: she deleted her account. The last event that names her.
    case AccountDeleted = 'account_deleted';
    case SessionRefreshed = 'session_refreshed';
    case TokenReuse = 'token_reuse';
    case Logout = 'logout';
    case DeviceRevoked = 'device_revoked';
    case SuspendedAccessAttempt = 'suspended_access_attempt';

    // ---- Verification (Phase 3) ---------------------------------------
    case DocumentRejected = 'document_rejected';
    case DocumentAccessed = 'document_accessed';

    /**
     * One member was handed another member's phone number (Feature 03 v5 §426's call icons).
     *
     * 🔒 Logged because it is a disclosure and not a read. The gates are narrow — a passenger from
     * booking acceptance, a driver only for the one passenger she is approaching once under way —
     * and a number that is handed over rather than masked is a thing that should be answerable
     * afterwards: who got whose, on which booking, and when.
     */
    case PhoneNumberDisclosed = 'phone_number_disclosed';
    case VerificationSubmitted = 'verification_submitted';
    case VerificationApproved = 'verification_approved';
    case VerificationRejected = 'verification_rejected';

    // ---- Driver application (Phase 4) ---------------------------------
    case DriverDuplicateDetected = 'driver_duplicate_detected';
    case DriverApplicationSubmitted = 'driver_application_submitted';
    case DriverApproved = 'driver_approved';
    case DriverRejected = 'driver_rejected';
    case DriverSuspended = 'driver_suspended';
    case DriverLicenceExpired = 'driver_licence_expired';
    case DriverPaperAutoApproved = 'driver_paper_auto_approved';

    // ---- OTP lock (F1-5) ------------------------------------------------
    // Three wrong codes locked the number for this purpose (AUTH-08).
    case OtpLocked = 'otp_locked';

    /**
     * The default severity for this kind of event. A caller may still raise
     * it (a failed OTP is routine; the tenth in a minute is not), but never
     * has to invent one.
     */
    public function defaultRiskLevel(): SecurityRiskLevel
    {
        return match ($this) {
            // Reuse of a rotated refresh token means a token was captured:
            // there is no benign explanation, so it is always high.
            self::TokenReuse => SecurityRiskLevel::High,

            self::OtpRateLimited,
            // A fixed code in production, however narrow, is worth seeing in the medium list.
            self::ReviewOtpIssued,
            self::DeviceRevoked,
            self::SuspendedAccessAttempt,
            // A refused upload is either a mistake or a probe, and the two are
            // indistinguishable at the moment it happens.
            self::DocumentRejected,
            self::DriverSuspended,
            // Somebody spent every guess on a number. A typo does that rarely; a probe always.
            self::OtpLocked => SecurityRiskLevel::Medium,

            // Two people claiming the same national id or licence is the
            // signature of identity fraud, and Chapter 3 §16 says such an
            // application must never be approved automatically.
            self::DriverDuplicateDetected => SecurityRiskLevel::High,

            default => SecurityRiskLevel::Low,
        };
    }
}
