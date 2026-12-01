<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Support\RideDaySettings;
use Illuminate\Support\Facades\DB;

final readonly class DisputeUnpaidRideAction
{
    public function execute(User $passenger, UnpaidRide $ride, string $note): UnpaidRide
    {
        if ($ride->passenger_user_id !== $passenger->getKey()) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return DB::transaction(function () use ($ride, $note): UnpaidRide {
            $locked = UnpaidRide::query()->whereKey($ride->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->disputed_at !== null || ! $locked->status->canTransitionTo(UnpaidRideStatus::OnHold)) {
                throw DomainException::of(ErrorCode::ValidationFailed, fields: ['appeal' => ['ALREADY_APPEALED']]);
            }

            $locked->loadMissing('settleBooking.scheduledTrip');
            $disputeBy = $locked->settleBooking?->scheduledTrip?->departure_at ?? $locked->settle_by;

            if ($disputeBy !== null && $disputeBy->isPast()) {
                throw DomainException::of(ErrorCode::ValidationFailed, fields: ['appeal' => ['APPEAL_WINDOW_CLOSED']]);
            }

            $locked->forceFill([
                'status' => UnpaidRideStatus::OnHold->value,
                'disputed_at' => now(),
                'dispute_note' => mb_substr($note, 0, 255),
                'answer_by' => now()->addDays(RideDaySettings::unpaidDisputeAnswerDays()),
            ])->save();

            OwedRides::refresh((string) $locked->passenger_user_id, (string) $locked->driver_user_id);

            CardChanges::of((string) $locked->passenger_user_id, CardKind::UnpaidEntry, (string) $locked->getKey())->flush();

            return $locked->refresh();
        });
    }
}
