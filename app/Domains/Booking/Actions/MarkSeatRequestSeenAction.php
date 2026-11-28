<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\RequestGroup;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use Illuminate\Support\Facades\DB;

final readonly class MarkSeatRequestSeenAction
{
    public const array ANSWERS = [
        SeatRequestStatus::Approved,
        SeatRequestStatus::Rejected,
        SeatRequestStatus::Expired,
        SeatRequestStatus::CounterofferDeclined,
    ];

    public function execute(SeatRequest $request): SeatRequest
    {
        if (! in_array($request->status, self::ANSWERS, true) || $request->seen_at !== null) {
            return $request;
        }

        return DB::transaction(function () use ($request): SeatRequest {
            $changes = new CardChanges;

            foreach (RequestGroup::legs($request) as $leg) {
                if ($leg->seen_at === null && in_array($leg->status, self::ANSWERS, true)) {
                    $leg->forceFill(['seen_at' => now()])->save();
                    $changes->add((string) $leg->passenger_user_id, CardKind::SeatRequest, (string) $leg->id);
                }
            }

            $changes->flush();

            return $request->refresh();
        });
    }
}
