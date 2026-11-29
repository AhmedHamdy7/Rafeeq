<?php

namespace App\Domains\Notification\Support;

use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\Support\BookingCardState;
use App\Domains\Card\Support\CardPriority;
use App\Domains\Card\Support\ChangeProposalCardState;
use App\Domains\Card\Support\DriveCardState;
use App\Domains\Card\Support\SeatOfferCardState;
use App\Domains\Card\Support\SeatRequestCardState;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class NotificationTargets
{
    private const string TIMEZONE = 'Africa/Cairo';

    private const array REQUEST_FIRST = [
        NotificationType::SeatRequested,
        NotificationType::SeatRequestSent,
        NotificationType::WaitlistApplicationReceived,
        NotificationType::SeatApproved,
        NotificationType::SeatApprovedPartly,
        NotificationType::SeatDeclined,
        NotificationType::SeatRequestExpired,
        NotificationType::PickupSuggested,
        NotificationType::SeatCounterofferAnswered,
        NotificationType::RiderAutoBooked,
        NotificationType::RemovedFromWaitlist,
    ];

    /**
     * @param  iterable<Notification>  $rows
     * @return array<string, array{kind: string, id: string, card: array<string, mixed>|null}|null>
     */
    public static function for(iterable $rows, User $viewer): array
    {
        $refs = [];

        foreach ($rows as $row) {
            $refs[(string) $row->id] = self::reference($row);
        }

        $ids = [];

        foreach ($refs as $ref) {
            if ($ref !== null) {
                $ids[$ref['kind']][] = $ref['id'];
            }
        }

        $cards = [];

        foreach ($ids as $kind => $list) {
            $cards[$kind] = match ($kind) {
                CardKind::SeatRequest->value => self::requests($list, $viewer),
                CardKind::SeatOffer->value => self::offers($list),
                CardKind::Booking->value => self::bookings($list, $viewer),
                CardKind::ChangeProposal->value => self::proposals($list, $viewer),
                CardKind::Drive->value => self::drives($list),
                CardKind::Demand->value => self::demands($list),
                default => [],
            };
        }

        $targets = [];

        foreach ($refs as $rowId => $ref) {
            $targets[$rowId] = $ref === null ? null : [
                'kind' => $ref['kind'],
                'id' => $ref['id'],
                'card' => ($cards[$ref['kind']][$ref['id']] ?? null)?->toArray(),
            ];
        }

        return $targets;
    }

    /**
     * @return array{kind: string, id: string}|null
     */
    public static function reference(Notification $row): ?array
    {
        $data = (array) ($row->data ?? []);
        $type = NotificationType::tryFrom((string) $row->type);
        $requestFirst = $type !== null && in_array($type, self::REQUEST_FIRST, true);

        $order = [
            ['changeProposalId', CardKind::ChangeProposal],
            ['offerId', CardKind::SeatOffer],
            ...($requestFirst ? [['seatRequestId', CardKind::SeatRequest], ['bookingId', CardKind::Booking]] : [['bookingId', CardKind::Booking], ['seatRequestId', CardKind::SeatRequest]]),
            ['tripId', CardKind::Drive],
            ['demandId', CardKind::Demand],
        ];

        foreach ($order as [$key, $kind]) {
            if (isset($data[$key]) && $data[$key] !== '') {
                return ['kind' => $kind->value, 'id' => (string) $data[$key]];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function requests(array $ids, User $viewer): array
    {
        return self::keyed(SeatRequest::query()->whereKey(array_unique($ids))->get(['id', 'passenger_user_id', 'status', 'updated_at']), fn (SeatRequest $request): Card => (string) $request->passenger_user_id === (string) $viewer->id
            ? SeatRequestCardState::forPassenger($request->status, $request->updated_at)
            : SeatRequestCardState::forDriver($request->status, $request->updated_at));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function offers(array $ids): array
    {
        return self::keyed(SeatOffer::query()->whereKey(array_unique($ids))->get(['id', 'status', 'source', 'updated_at']), fn (SeatOffer $offer): Card => SeatOfferCardState::forPassenger(
            $offer->status,
            SeatOfferSource::tryFrom((string) $offer->getRawOriginal('source')),
            $offer->updated_at,
        ));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function bookings(array $ids, User $viewer): array
    {
        $rows = Booking::query()
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->whereIn('bookings.id', array_unique($ids))
            ->get(['bookings.id', 'bookings.passenger_user_id', 'bookings.status', 'bookings.updated_at', 'scheduled_trips.status as trip_status', 'scheduled_trips.trip_date as trip_day']);

        return self::keyed($rows, function (Booking $booking) use ($viewer): Card {
            $tripStatus = ScheduledTripStatus::tryFrom((string) $booking->getAttribute('trip_status')) ?? ScheduledTripStatus::Scheduled;
            $isToday = substr((string) $booking->getAttribute('trip_day'), 0, 10) === CarbonImmutable::now(self::TIMEZONE)->toDateString();

            if ((string) $booking->passenger_user_id !== (string) $viewer->id) {
                return BookingCardState::forDriver($booking->status, updatedAt: $booking->updated_at);
            }

            $phase = in_array($tripStatus, [ScheduledTripStatus::Preparing, ScheduledTripStatus::EnRoute, ScheduledTripStatus::InProgress], true)
                ? BookingCardState::PHASE_EN_ROUTE
                : BookingCardState::PHASE_SCHEDULED;

            return BookingCardState::forPassenger($booking->status, $phase, $isToday, updatedAt: $booking->updated_at);
        });
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function proposals(array $ids, User $viewer): array
    {
        $proposals = ChangeProposal::query()->whereKey(array_unique($ids))->get(['id', 'status', 'updated_at']);
        $mine = ChangeProposalRider::query()
            ->whereIn('change_proposal_id', $proposals->pluck('id'))
            ->where('passenger_user_id', $viewer->id)
            ->get(['change_proposal_id', 'response'])
            ->keyBy('change_proposal_id');

        return self::keyed($proposals, fn (ChangeProposal $proposal): Card => ChangeProposalCardState::forPassenger(
            $proposal->status,
            $mine->get($proposal->id)?->response ?? ChangeRiderResponse::None,
            $proposal->updated_at,
        ));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function drives(array $ids): array
    {
        return self::keyed(ScheduledTrip::query()->whereKey(array_unique($ids))->get(['id', 'status', 'trip_date', 'updated_at']), fn (ScheduledTrip $trip): Card => DriveCardState::forDriver(
            $trip->status,
            $trip->trip_date->toDateString() === CarbonImmutable::now(self::TIMEZONE)->toDateString(),
            $trip->updated_at,
        ));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function demands(array $ids): array
    {
        return self::keyed(CommuteDemand::query()->whereKey(array_unique($ids))->get(['id', 'updated_at']), fn (CommuteDemand $demand): Card => new Card(
            CardTag::Waiting,
            PassengerCardReason::WaitingForDriver,
            0,
            null,
            CardPriority::WATCHING,
            $demand->updated_at,
        ));
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $models
     * @param  callable(T): Card  $resolve
     * @return array<string, Card>
     */
    private static function keyed(Collection $models, callable $resolve): array
    {
        $cards = [];

        foreach ($models as $model) {
            $cards[(string) $model->getKey()] = $resolve($model);
        }

        return $cards;
    }
}
