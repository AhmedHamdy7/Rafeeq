<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Identity\Models\User;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\UserVerification;

final class AutoBook
{
    public static function riderQualifies(bool $verified, ?float $rating, int $minRatingTenths): bool
    {
        return $verified && ($rating === null || (int) round($rating * 10) >= $minRatingTenths);
    }

    public static function passes(FitLevel $fit, bool $verified, ?float $rating, int $minRatingTenths): bool
    {
        return $fit === FitLevel::Fits && self::riderQualifies($verified, $rating, $minRatingTenths);
    }

    public static function riderOf(User $passenger): bool
    {
        $verified = UserVerification::query()
            ->where('user_id', $passenger->id)
            ->where('type', VerificationType::GovernmentId->value)
            ->where('status', VerificationStatus::Approved->value)
            ->exists();

        $passenger->loadMissing('stats');
        $rating = $passenger->stats?->avg_rating_as_passenger;

        return self::riderQualifies($verified, $rating === null ? null : (float) $rating, BookingRules::autoBookMinRatingTenths());
    }
}
