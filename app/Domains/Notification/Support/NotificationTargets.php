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
use App\Domains\Card\Support\PassengerBookingCard;
use App\Domains\Card\Support\SeatOfferCardState;
use App\Domains\Card\Support\SeatRequestCardState;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Http\Resources\HerBookingChanges;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /** @var array<string, array<string, string>> */
    private static array $others = [];

    /** @var array<string, string> */
    private static array $offerRequests = [];

    /**
     * @param  iterable<Notification>  $rows
     * @return array<string, array{kind: string, id: string, card: array<string, mixed>|null, person: array{firstName: string|null}|null}|null>
     */
    public static function for(iterable $rows, User $viewer): array
    {
        self::$others = [];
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

        foreach ($ids as $kind => $list) {
            self::$others[$kind] = (self::$others[$kind] ?? []) + self::people($kind, array_values(array_unique($list)));
        }

        $userIds = array_values(array_unique(array_merge([], ...array_values(array_map('array_values', self::$others)))));
        $names = $userIds === [] ? collect() : User::withTrashed()->whereKey($userIds)->pluck('public_first_name', 'id');
        $people = [];

        foreach (self::$others as $kind => $byId) {
            foreach ($byId as $id => $userId) {
                $people[$kind][$id] = $userId === (string) $viewer->id ? null : $names->get($userId);
            }
        }

        self::$others = [];

        $targets = [];

        foreach ($refs as $rowId => $ref) {
            $firstName = $ref === null ? null : ($people[$ref['kind']][$ref['id']] ?? null);
            $targets[$rowId] = $ref === null ? null : [
                'kind' => $ref['kind'],
                'id' => $ref['id'],
                'card' => ($cards[$ref['kind']][$ref['id']] ?? null)?->toArray(),
                'person' => $firstName === null ? null : ['firstName' => $firstName],
                'seatRequestId' => $ref['kind'] === CardKind::SeatOffer->value ? (self::$offerRequests[$ref['id']] ?? null) : null,
            ];
        }

        self::$offerRequests = [];

        return $targets;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string|null>
     */
    private static function people(string $kind, array $ids): array
    {
        $rows = match ($kind) {
            CardKind::SeatOffer->value => DB::table('seat_offers')
                ->join('scheduled_trips', 'scheduled_trips.id', '=', 'seat_offers.scheduled_trip_id')
                ->join('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
                ->whereIn('seat_offers.id', $ids)
                ->pluck('commute_offers.driver_profile_id', 'seat_offers.id'),
            CardKind::ChangeProposal->value => DB::table('change_proposals')
                ->join('commute_offers', 'commute_offers.id', '=', 'change_proposals.commute_offer_id')
                ->whereIn('change_proposals.id', $ids)
                ->pluck('commute_offers.driver_profile_id', 'change_proposals.id'),
            default => collect(),
        };

        return $rows->map(fn ($id): string => (string) $id)->all();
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
        $rows = SeatRequest::query()
            ->leftJoin('commute_offers', 'commute_offers.id', '=', 'seat_requests.commute_offer_id')
            ->whereIn('seat_requests.id', array_unique($ids))
            ->get(['seat_requests.id', 'seat_requests.passenger_user_id', 'seat_requests.status', 'seat_requests.updated_at', 'commute_offers.driver_profile_id as driver_id']);

        foreach ($rows as $row) {
            self::$others[CardKind::SeatRequest->value][(string) $row->id] = (string) $row->passenger_user_id === (string) $viewer->id ? (string) $row->getAttribute('driver_id') : (string) $row->passenger_user_id;
        }

        return self::keyed($rows, fn (SeatRequest $request): Card => (string) $request->passenger_user_id === (string) $viewer->id
            ? SeatRequestCardState::forPassenger($request->status, $request->updated_at)
            : SeatRequestCardState::forDriver($request->status, $request->updated_at));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function offers(array $ids): array
    {
        return self::keyed(SeatOffer::query()->whereKey(array_unique($ids))->get(['id', 'status', 'source', 'updated_at', 'seat_request_id']), function (SeatOffer $offer): Card {
            self::$offerRequests[(string) $offer->id] = (string) $offer->seat_request_id;

            return SeatOfferCardState::forPassenger(
                $offer->status,
                SeatOfferSource::tryFrom((string) $offer->getRawOriginal('source')),
                $offer->updated_at,
            );
        });
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Card>
     */
    private static function bookings(array $ids, User $viewer): array
    {
        $rows = Booking::query()
            ->whereKey(array_unique($ids))
            ->with(['scheduledTrip.commuteOffer', 'scheduledTrip.tripSession', 'attendance'])
            ->get();

        HerBookingChanges::primeUnpaid($rows);

        foreach ($rows as $row) {
            self::$others[CardKind::Booking->value][(string) $row->id] = (string) $row->passenger_user_id === (string) $viewer->id ? (string) $row->driver_profile_id : (string) $row->passenger_user_id;
        }

        return self::keyed($rows, fn (Booking $booking): Card => (string) $booking->passenger_user_id === (string) $viewer->id
            ? PassengerBookingCard::for($booking)
            : BookingCardState::forDriver($booking->status, updatedAt: $booking->updated_at));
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
