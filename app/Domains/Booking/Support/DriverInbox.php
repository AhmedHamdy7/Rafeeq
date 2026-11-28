<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;

final class DriverInbox
{
    public const array ANSWERED = ['approved', 'rejected', 'expired', 'counteroffered'];

    /**
     * @return array{needsYou: int, waitingList: int, answered: int}
     */
    public static function counts(string $driverUserId): array
    {
        $row = SeatRequest::query()
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('driver_profile_id', $driverUserId)->select('id'))
            ->selectRaw('SUM(status = ?) as needs_you', [SeatRequestStatus::Pending->value])
            ->selectRaw('SUM(status = ?) as waiting_list', [SeatRequestStatus::Waitlisted->value])
            ->selectRaw('SUM(status IN (?, ?, ?, ?) AND updated_at >= ?) as answered', [...self::ANSWERED, now()->subDays(BookingRules::answeredListDays())])
            ->toBase()
            ->first();

        return [
            'needsYou' => (int) ($row->needs_you ?? 0),
            'waitingList' => (int) ($row->waiting_list ?? 0),
            'answered' => (int) ($row->answered ?? 0),
        ];
    }
}
