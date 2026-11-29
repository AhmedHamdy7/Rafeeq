<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\DebtNotices;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

final readonly class DecideUnpaidRideAction
{
    public const string UPHELD = 'upheld';

    public const string OVERTURNED = 'overturned';

    public function execute(UnpaidRide $ride, string $decision, ?string $adminId = null): UnpaidRide
    {
        $to = $decision === self::OVERTURNED ? UnpaidRideStatus::Overturned : UnpaidRideStatus::Open;

        return DB::transaction(function () use ($ride, $decision, $to, $adminId): UnpaidRide {
            $locked = UnpaidRide::query()->whereKey($ride->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== UnpaidRideStatus::OnHold || ! $locked->status->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::Conflict, fields: ['status' => [strtoupper($locked->status->value)]]);
            }

            $locked->forceFill([
                'status' => $to->value,
                'decision' => $decision,
                'decided_at' => now(),
                'decided_by_admin_id' => $adminId,
            ])->save();

            $booking = Booking::query()->findOrFail($locked->booking_id);

            if ($to === UnpaidRideStatus::Overturned) {
                ReliabilityLedger::record(
                    (string) $locked->driver_user_id,
                    ReliabilityEventKind::DriverFalseUnpaidReport,
                    booking: $booking,
                );

                DriverFees::charge($booking, DriverFees::PAYMENT_LIE, FeeSettings::paymentLieDriverPercent(), 'PAY-31');
            }

            OwedRides::refresh((string) $locked->passenger_user_id, (string) $locked->driver_user_id);

            $this->tellHer($locked, $decision);

            CardChanges::of((string) $locked->passenger_user_id, CardKind::UnpaidEntry, (string) $locked->getKey())->flush();

            return $locked->refresh();
        });
    }

    private function tellHer(UnpaidRide $ride, string $decision): void
    {
        $passenger = User::query()->find($ride->passenger_user_id);
        $driver = User::query()->find($ride->driver_user_id);

        if ($passenger === null) {
            return;
        }

        Notifier::send($passenger, NotificationType::UnpaidDisputeDecided, params: [
            'name' => $driver?->public_first_name ?? '',
            'amount' => DebtNotices::egp((int) $ride->amount_piastres),
        ], data: [
            'unpaidRideId' => (string) $ride->getKey(),
            'decision' => $decision,
        ], wording: $decision === self::OVERTURNED ? 'unpaid_dispute_decided_overturned' : null, dedupeKey: "unpaid_dispute_decided:{$ride->getKey()}");
    }
}
