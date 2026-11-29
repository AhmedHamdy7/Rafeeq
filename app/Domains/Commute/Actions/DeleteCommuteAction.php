<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\DeletePlan;
use App\Domains\Commute\Support\TripPair;
use App\Domains\Identity\Models\User;
use App\Domains\Outbox\Enums\OutboxEffect;
use App\Domains\Outbox\Support\Effects;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class DeleteCommuteAction
{
    /**
     * @return array{0: CommuteOffer, 1: UndoToken}
     */
    public function execute(User $driver, CommuteOffer $offer): array
    {
        $pair = TripPair::of($offer);

        return DB::transaction(function () use ($driver, $offer, $pair): array {
            $offers = CommuteOffer::query()->whereKey($pair->ids())->orderBy('id')->lockForUpdate()->get();

            foreach ($offers as $one) {
                CommuteState::assertCanTransitionTo($one, CommuteOfferStatus::Archived);
            }

            self::assertNoLiveDrive($pair->ids());

            $plan = DeletePlan::for($pair);

            return Undo::run($driver, UndoableAction::CommuteDelete, function () use ($offers, $offer, $plan, $driver): array {
                $previous = [];

                foreach ($offers as $one) {
                    $previous[(string) $one->getKey()] = $one->status->value;

                    $one->forceFill([
                        'status' => CommuteOfferStatus::Archived->value,
                        'archived_at' => now(),
                    ])->save();
                }

                $deletion = (string) Str::ulid();

                Effects::record(OutboxEffect::CommuteDeletion, [
                    'deletionId' => $deletion,
                    'driverId' => (string) $driver->getKey(),
                    'commuteIds' => array_keys($previous),
                    'nextTripId' => $plan->nextDrive === null ? null : (string) $plan->nextDrive->getKey(),
                    'feePercent' => $plan->feePiastres === 0 ? 0 : $plan->feePercent,
                ], $deletion);

                return [$offer->refresh(), ['previous' => $previous]];
            });
        });
    }

    /**
     * @param  list<string>  $commuteIds
     */
    public static function assertNoLiveDrive(array $commuteIds): void
    {
        $live = ScheduledTrip::query()
            ->whereIn('commute_offer_id', $commuteIds)
            ->whereIn('status', [ScheduledTripStatus::Preparing->value, ScheduledTripStatus::EnRoute->value, ScheduledTripStatus::InProgress->value])
            ->value('id');

        if ($live !== null) {
            throw DomainException::of(ErrorCode::CommuteLive, fields: ['tripId' => [(string) $live]]);
        }
    }
}
