<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Models\CommuteOffer;

final class AutoBookSuggestion
{
    public static function noteAccept(SeatRequest $request): void
    {
        $offer = CommuteOffer::query()->whereKey($request->commute_offer_id)->first();

        if ($offer === null || $offer->auto_book_enabled || $offer->auto_book_offered_at !== null || $request->fit_level !== FitLevel::Fits || $request->booked_instantly) {
            return;
        }

        $fitting = SeatRequest::query()
            ->where('commute_offer_id', $offer->id)
            ->where('status', SeatRequestStatus::Approved->value)
            ->where('fit_level', FitLevel::Fits->value)
            ->where('booked_instantly', false)
            ->count();

        if ($fitting >= BookingRules::autoBookOfferAfter()) {
            $offer->forceFill(['auto_book_offered_at' => now()])->save();
        }
    }

    /**
     * @return array{commuteId: string, examples: list<string>}|null
     */
    public static function forDriver(string $driverUserId): ?array
    {
        $offer = CommuteOffer::query()
            ->where('driver_profile_id', $driverUserId)
            ->whereNotNull('auto_book_offered_at')
            ->whereNull('auto_book_answered_at')
            ->where('auto_book_enabled', false)
            ->orderBy('auto_book_offered_at')
            ->first(['id']);

        if ($offer === null) {
            return null;
        }

        $examples = SeatRequest::query()
            ->join('users', 'users.id', '=', 'seat_requests.passenger_user_id')
            ->where('seat_requests.commute_offer_id', $offer->id)
            ->where('seat_requests.status', SeatRequestStatus::Approved->value)
            ->where('seat_requests.fit_level', FitLevel::Fits->value)
            ->orderBy('seat_requests.responded_at')
            ->limit(2)
            ->pluck('users.public_first_name')
            ->map(fn ($name): string => (string) $name)
            ->all();

        return ['commuteId' => (string) $offer->id, 'examples' => $examples];
    }
}
