<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteType;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\ChangeAnswerDeadline;
use App\Domains\Commute\Support\ChangeImpact;
use App\Domains\Commute\Support\ChangeSettings;
use App\Domains\Commute\Support\ChangeTemplate;
use App\Domains\Commute\Support\ChangeTerms;
use App\Domains\Commute\Support\CommuteOverlap;
use App\Domains\Geo\Support\Polyline;
use App\Domains\Geo\ValueObjects\Route;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\Distance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class ProposeCommuteChangeAction
{
    public function __construct(
        private SaveCommuteRouteAction $route,
        private ChangeImpact $impact,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{affected: list<array<string, mixed>>, unaffectedLegs: list<string>, answerBy: string|null, answerByLocal: string|null, effectiveFrom: string}
     */
    public function preview(CommuteOffer $offer, array $input): array
    {
        $terms = $this->checked($offer, $input);
        $riders = $this->impact->riders($terms);
        $affected = [];
        $touched = [];
        $latest = null;

        foreach ($riders as $rider) {
            foreach ($rider['perLeg'] as $leg => $times) {
                $touched[$leg] = true;
                $weekdays = [];

                foreach (Weekday::inMask($times['weekdaysMask']) as $day) {
                    $weekdays[] = $day->value;
                }

                $affected[] = [
                    'firstName' => $rider['firstName'],
                    'leg' => (string) $leg,
                    'weekdays' => $weekdays,
                    'previousPickupLocal' => $times['previousPickupLocal'],
                    'newPickupLocal' => $times['newPickupLocal'],
                    'answerBy' => $rider['answerBy']?->toIso8601String(),
                    'answerByLocal' => $rider['answerBy']?->setTimezone(ChangeAnswerDeadline::TIMEZONE)->format('Y-m-d H:i:s'),
                ];
            }

            if ($rider['answerBy'] !== null && ($latest === null || $rider['answerBy']->gt($latest))) {
                $latest = $rider['answerBy'];
            }
        }

        $unaffected = [];

        foreach (array_keys($terms->legs) as $leg) {
            if (! isset($touched[$leg])) {
                $unaffected[] = (string) $leg;
            }
        }

        return [
            'affected' => $affected,
            'unaffectedLegs' => $unaffected,
            'answerBy' => $latest?->toIso8601String(),
            'answerByLocal' => $latest?->setTimezone(ChangeAnswerDeadline::TIMEZONE)->format('Y-m-d H:i:s'),
            'effectiveFrom' => $terms->effectiveFrom,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function propose(CommuteOffer $offer, array $input): ChangeProposal
    {
        $terms = $this->checked($offer, $input);
        $riders = $this->impact->riders($terms);

        return DB::transaction(function () use ($terms, $riders): ChangeProposal {
            $open = ChangeProposal::query()
                ->where('status', ChangeProposalStatus::Pending->value)
                ->where(fn ($query) => $query
                    ->whereIn('commute_offer_id', array_map(fn (CommuteOffer $leg): string => (string) $leg->getKey(), array_values($terms->legs)))
                    ->orWhereIn('linked_commute_offer_id', array_map(fn (CommuteOffer $leg): string => (string) $leg->getKey(), array_values($terms->legs))))
                ->lockForUpdate()
                ->exists();

            if ($open) {
                throw DomainException::of(ErrorCode::ChangeProposalAlreadyOpen);
            }

            $proposal = new ChangeProposal;
            $proposal->forceFill([
                'commute_offer_id' => $terms->offer->getKey(),
                'linked_commute_offer_id' => $terms->linked()?->getKey(),
                'changes' => $terms->changes(),
                'previous' => $terms->previous(),
                'note' => $terms->note,
                'status' => ChangeProposalStatus::Pending->value,
                'effective_from' => $terms->effectiveFrom,
            ])->save();

            $changes = CardChanges::of((string) $terms->offer->driver_profile_id, CardKind::ChangeProposal, (string) $proposal->getKey());
            $driver = User::query()->find($terms->offer->driver_profile_id);

            foreach ($riders as $rider) {
                if ($rider['answerBy'] === null) {
                    continue;
                }

                $row = $this->addRider($proposal, $rider);
                $changes->add($rider['userId'], CardKind::ChangeProposal, (string) $proposal->getKey());
                self::tellReceived($row, $driver);
            }

            $changes->flush();

            return $proposal;
        });
    }

    /**
     * @param  array<string, mixed>  $rider
     */
    public function addRider(ChangeProposal $proposal, array $rider): ChangeProposalRider
    {
        $row = new ChangeProposalRider;
        $row->forceFill([
            'change_proposal_id' => $proposal->getKey(),
            'passenger_user_id' => $rider['userId'],
            'legs' => array_values(array_unique($rider['legs'])),
            'weekdays_mask' => $rider['weekdaysMask'],
            'last_ride_date' => $rider['lastRideDate'],
            'answer_by' => $rider['answerBy'],
            'response' => ChangeRiderResponse::None->value,
        ])->save();

        return $row;
    }

    public static function tellReceived(ChangeProposalRider $row, ?User $driver): void
    {
        $row->loadMissing('passenger', 'changeProposal');

        if ($row->passenger === null) {
            return;
        }

        Notifier::send($row->passenger, NotificationType::TimeChangeReceived, [
            'name' => (string) $driver?->public_first_name,
            'date' => $row->changeProposal->effective_from->toDateString(),
        ], [
            'changeProposalId' => (string) $row->change_proposal_id,
            'commuteId' => (string) $row->changeProposal->commute_offer_id,
            'answerBy' => $row->answer_by->toIso8601String(),
            'effectiveFrom' => $row->changeProposal->effective_from->toDateString(),
        ], dedupeKey: "time_change_received:{$row->getKey()}");
    }

    public function withdraw(ChangeProposal $proposal): ChangeProposal
    {
        return DB::transaction(function () use ($proposal): ChangeProposal {
            $locked = ChangeProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->canTransitionTo(ChangeProposalStatus::Withdrawn)) {
                throw DomainException::of(ErrorCode::ChangeProposalNotLive, fields: [
                    'status' => [strtoupper($locked->status->value)],
                ]);
            }

            $locked->forceFill([
                'status' => ChangeProposalStatus::Withdrawn->value,
                'withdrawn_at' => now(),
            ])->save();

            $changes = CardChanges::of((string) $locked->commuteOffer?->driver_profile_id, CardKind::ChangeProposal, (string) $locked->getKey());

            foreach ($locked->riders()->pluck('passenger_user_id') as $userId) {
                $changes->add((string) $userId, CardKind::ChangeProposal, (string) $locked->getKey());
            }

            $changes->flush();

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function checked(CommuteOffer $offer, array $input): ChangeTerms
    {
        if (! $offer->isActive()) {
            throw DomainException::of(ErrorCode::CommuteNotEditable);
        }

        $terms = ChangeTerms::fromInput($offer, $input);
        $earliest = CarbonImmutable::now(ChangeAnswerDeadline::TIMEZONE)->startOfDay()->addDays(ChangeSettings::noticeDays());

        if (CarbonImmutable::parse($terms->effectiveFrom, ChangeAnswerDeadline::TIMEZONE)->lt($earliest)) {
            throw DomainException::of(ErrorCode::ChangeTooSoon, fields: [
                'earliestEffectiveFrom' => [$earliest->toDateString()],
            ]);
        }

        $refused = [];

        if ($terms->arriveBy !== null && $terms->leg(CommuteDirection::Going) === null) {
            $refused['arriveByLocal'] = [__('commute.schedule.return_timed_by_leave')];
        }

        if ($terms->leaveAt !== null && $terms->leg(CommuteDirection::Return) === null) {
            $refused['leaveAtLocal'] = [__('commute.schedule.going_timed_by_arrival')];
        }

        if ($terms->daysMask !== null && $offer->commute_type === CommuteType::OneTime) {
            $refused['daysMask'] = [__('validation.custom.change_proposal.one_time_days')];
        }

        if ($refused !== []) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: $refused);
        }

        if (! $terms->changesAnything()) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'changes' => [__('validation.custom.change_proposal.required')],
            ]);
        }

        $this->assertPickupsOnTheWay($offer, $terms->pickupPoints);

        foreach ($terms->legs as $leg) {
            CommuteOverlap::assertNone($leg, ChangeTemplate::rows($terms, $leg));
        }

        return $terms;
    }

    /**
     * @param  list<array<string, mixed>>|null  $points
     */
    private function assertPickupsOnTheWay(CommuteOffer $offer, ?array $points): void
    {
        if ($points === null || $points === []) {
            return;
        }

        $offer->loadMissing('locations');

        $origin = $offer->locations->firstWhere('type', CommuteLocationType::Origin);
        $destination = $offer->locations->firstWhere('type', CommuteLocationType::Destination);

        if ($origin === null || $destination === null) {
            return;
        }

        $route = $offer->route_polyline === null || ! Polyline::isReadable($offer->route_polyline) ? null : new Route(
            polyline: $offer->route_polyline,
            distance: Distance::fromMetres((int) $offer->route_distance_meters),
            durationSeconds: (int) $offer->route_duration_seconds,
        );

        $this->route->assertStopsAreOnTheWay(
            new Coordinate((float) $origin->lat, (float) $origin->lng),
            new Coordinate((float) $destination->lat, (float) $destination->lng),
            $points,
            [],
            $route,
        );
    }
}
