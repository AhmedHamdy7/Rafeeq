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
        $rider = User::query()
            ->leftJoin('user_stats', 'user_stats.user_id', '=', 'users.id')
            ->where('users.id', $passenger->id)
            ->select('user_stats.avg_rating_as_passenger as rating')
            ->addSelect(['verified' => UserVerification::query()
                ->selectRaw('count(*)')
                ->whereColumn('user_verifications.user_id', 'users.id')
                ->where('type', VerificationType::GovernmentId->value)
                ->where('status', VerificationStatus::Approved->value)])
            ->toBase()
            ->first();

        return $rider !== null && self::riderQualifies(
            (int) $rider->verified > 0,
            $rider->rating === null ? null : (float) $rider->rating,
            BookingRules::autoBookMinRatingTenths(),
        );
    }
}
