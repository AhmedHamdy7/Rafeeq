<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Rating\Actions\SubmitRatingAction;
use App\Domains\Rating\Models\Rating;
use App\Domains\Trip\Enums\DisputeResolution;
use App\Domains\Trip\Enums\WarningFeeStatus;
use App\Domains\Trip\Models\MemberWarning;

final class PastOutcome
{
    public static function of(Booking $booking): ?string
    {
        return match ($booking->status) {
            BookingStatus::Completed => 'completed',
            BookingStatus::CancelledByPassenger => 'cancelled_by_you',
            BookingStatus::NoShow => 'missed',
            BookingStatus::EndedEarly => 'ended_early',
            default => null,
        };
    }

    public static function rateBy(Booking $booking, ?string $viewerId): ?string
    {
        if (! in_array($booking->status, [BookingStatus::Completed, BookingStatus::EndedEarly], true)) {
            return null;
        }

        if ($booking->ratings->contains(fn (Rating $rating): bool => $rating->reviewer_user_id === $viewerId)) {
            return null;
        }

        $deadline = app(SubmitRatingAction::class)->deadlineFor($booking);

        return $deadline->isPast() ? null : $deadline->toIso8601String();
    }

    /**
     * @return array{kind: string, feePiastres: int, status: string}|null
     */
    public static function warning(Booking $booking): ?array
    {
        $warning = $booking->memberWarnings->sortByDesc('id')->first();

        if (! $warning instanceof MemberWarning) {
            return null;
        }

        return [
            'kind' => $warning->kind->value,
            'feePiastres' => in_array($warning->fee_status, [WarningFeeStatus::Pending, WarningFeeStatus::Charged], true) ? (int) $warning->fee_piastres : 0,
            'status' => match (true) {
                in_array($warning->dispute_resolution, [DisputeResolution::Overturned, DisputeResolution::Refunded], true) => 'removed',
                $warning->disputed_at !== null && $warning->dispute_resolution === null => 'disputed',
                default => 'counted',
            },
        ];
    }
}
