<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\PausePlan;
use App\Domains\Commute\Support\TripPair;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Reliability\Enums\ReliabilityEventCause;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class SchedulePauseAction
{
    public const string RULE = 'D-29';

    public function __construct(private ApplyPauseAction $apply) {}

    public function execute(CommuteOffer $offer, string $from): CommuteOffer
    {
        $pair = TripPair::of($offer);

        return DB::transaction(function () use ($pair, $offer, $from): CommuteOffer {
            $offers = CommuteOffer::query()->whereKey($pair->ids())->orderBy('id')->lockForUpdate()->get();

            foreach ($offers as $one) {
                self::assertPausable($one);
            }

            $plan = PausePlan::for($pair, $from);

            foreach ($offers as $one) {
                $one->forceFill([
                    'intake' => CommuteIntake::PausedForPause->value,
                    'paused_from' => $from,
                    'paused_at' => now(),
                    'pause_fee_piastres' => (string) $one->getKey() === (string) $offer->getKey() ? $plan->feePiastres : 0,
                ])->save();
            }

            foreach ($plan->firstDayBookings() as $booking) {
                DriverFees::charge($booking, DriverFees::PAUSE, DriverFees::cancelPercent($booking->scheduledTrip?->departure_at), self::RULE, self::instance($offer, $from));
            }

            if ($plan->feePiastres > 0) {
                ReliabilityLedger::record(
                    (string) $offer->driver_profile_id,
                    ReliabilityEventKind::DriverDisplacedPassenger,
                    booking: $plan->firstDayBookings()->first(),
                    commuteOfferId: (string) $offer->getKey(),
                    cause: ReliabilityEventCause::Pause,
                );
            }

            $this->tellRiders($offer, $plan, $from);

            if ($from <= CarbonImmutable::now('Africa/Cairo')->toDateString()) {
                foreach ($offers as $one) {
                    $this->apply->execute((string) $one->getKey());
                }
            }

            return $offer->refresh();
        });
    }

    public static function instance(CommuteOffer $offer, string $from): string
    {
        return "{$offer->getKey()}:{$from}";
    }

    public static function assertPausable(CommuteOffer $offer): void
    {
        if ($offer->status !== CommuteOfferStatus::Active
            || $offer->operation !== CommuteOperation::Running
            || $offer->intake !== CommuteIntake::Open) {
            throw DomainException::of(ErrorCode::CommuteNotPausable, fields: [
                'status' => [strtoupper($offer->status->value)],
                'intake' => [strtoupper($offer->intake->value)],
                'operation' => [strtoupper($offer->operation->value)],
            ]);
        }
    }

    private function tellRiders(CommuteOffer $offer, PausePlan $plan, string $from): void
    {
        $offer->loadMissing('driverProfile.user');
        $driver = $offer->driverProfile?->user;
        $changes = CardChanges::of((string) $offer->driver_profile_id, CardKind::Drive, (string) $offer->getKey());
        $riders = User::query()->whereKey(array_column($plan->riders(), 'userId'))->get()->keyBy('id');

        foreach ($plan->bookings() as $booking) {
            $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey());
        }

        foreach ($plan->riders() as $rider) {
            $user = $riders->get($rider['userId']);

            if ($user === null) {
                continue;
            }

            Notifier::send($user, NotificationType::CommutePausing, params: [
                'name' => (string) ($driver?->public_first_name ?? ''),
                'date' => CarbonImmutable::parse($from)->format('j/n'),
            ], data: [
                'commuteId' => (string) $offer->getKey(),
                'pausedFrom' => $from,
            ], dedupeKey: "commute_pausing:{$offer->getKey()}:{$from}:{$rider['userId']}");
        }

        $changes->flush();
    }
}
