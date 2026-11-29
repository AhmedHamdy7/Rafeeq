<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\OwedRides;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class MoveDueUnpaidRidesAction
{
    public function execute(): int
    {
        $moved = 0;

        UnpaidRide::query()
            ->where('status', UnpaidRideStatus::Open->value)
            ->where('settle_by', '<=', now())
            ->orderBy('id')
            ->chunkById(200, function (Collection $rides) use (&$moved): void {
                foreach ($rides as $ride) {
                    $moved += $this->move($ride) ? 1 : 0;
                }
            });

        return $moved;
    }

    private function move(UnpaidRide $ride): bool
    {
        return DB::transaction(function () use ($ride): bool {
            $locked = UnpaidRide::query()->whereKey($ride->getKey())->lock('for update skip locked')->first();

            if ($locked === null || $locked->status !== UnpaidRideStatus::Open) {
                return false;
            }

            $passenger = User::query()->withTrashed()->find($locked->passenger_user_id);
            $driver = User::query()->withTrashed()->find($locked->driver_user_id);
            $booking = Booking::query()->find($locked->booking_id);

            if ($passenger === null || $driver === null) {
                return false;
            }

            $entry = DebtLedger::charge(
                $passenger,
                DebtEntryType::UnpaidRide,
                (int) $locked->amount_piastres,
                'unpaid_ride',
                $booking,
                meta: ['unpaidRideId' => (string) $locked->getKey()],
                side: DebtSide::Passenger,
                idempotencyKey: "unpaid_ride:{$locked->getKey()}:passenger",
            );

            DebtLedger::credit(
                $driver,
                DebtEntryType::Credit,
                (int) $locked->amount_piastres,
                'unpaid_ride_settled',
                meta: ['unpaidRideId' => (string) $locked->getKey()],
                side: DebtSide::Driver,
                idempotencyKey: "unpaid_ride:{$locked->getKey()}:driver",
            );

            $locked->forceFill([
                'status' => UnpaidRideStatus::MovedToDebt->value,
                'settle_booking_id' => null,
                'settled_at' => now(),
                'debt_entry_id' => $entry->getKey(),
            ])->save();

            OwedRides::refresh((string) $locked->passenger_user_id, (string) $locked->driver_user_id);

            return true;
        });
    }
}
