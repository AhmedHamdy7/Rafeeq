<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteDirection;
use Illuminate\Database\Eloquent\Collection;

final class RequestGroup
{
    /**
     * @return Collection<int, SeatRequest>
     */
    public static function legs(SeatRequest $request, bool $lock = false): Collection
    {
        if ($request->request_group_id === null) {
            return new Collection([$request]);
        }

        $legs = SeatRequest::query()
            ->where('request_group_id', $request->request_group_id)
            ->with(['commuteOffer.driverProfile.user', 'passenger', 'scheduledTrip', 'counterofferedBy'])
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        return $legs->sortBy(fn (SeatRequest $leg): int => $leg->commuteOffer?->direction === CommuteDirection::Return ? 1 : 0)->values();
    }

    public static function key(SeatRequest $request): string
    {
        return (string) ($request->request_group_id ?? $request->id);
    }
}
