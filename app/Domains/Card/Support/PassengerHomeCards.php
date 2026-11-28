<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Actions\MarkSeatRequestSeenAction;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use Carbon\CarbonImmutable;

final class PassengerHomeCards
{
    private const int LIMIT = 20;

    private const int UNSEEN_DAYS = 14;

    private const string TIMEZONE = 'Africa/Cairo';

    /**
     * @param  array<string, mixed>|null  $journey
     * @return list<HomeCandidate>
     */
    public static function candidates(string $userId, ?array $journey, NextBoundary $boundary): array
    {
        $candidates = [];

        if ($journey !== null && ($status = BookingStatus::tryFrom(strtolower((string) ($journey['status'] ?? '')))) !== null) {
            $departure = isset($journey['departureAt']) ? CarbonImmutable::parse((string) $journey['departureAt']) : null;
            $boundary->offer($departure);

            $candidates[] = new HomeCandidate(
                CardKind::Booking->value,
                (string) $journey['id'],
                BookingCardState::forPassenger($status, (string) ($journey['phase'] ?? BookingCardState::PHASE_SCHEDULED), (bool) ($journey['isToday'] ?? false)),
                $departure,
                ['title' => [
                    'driverFirstName' => $journey['driver']['firstName'] ?? null,
                    'commitment' => ($journey['isOneRide'] ?? false) ? 'one_ride' : 'every_week',
                    'dateLocal' => isset($journey['departureLocal']) ? substr((string) $journey['departureLocal'], 0, 10) : null,
                    'pickupLocal' => isset($journey['pickup']['local']) ? substr((string) $journey['pickup']['local'], -5) : null,
                    'pickupLabel' => $journey['pickup']['label'] ?? null,
                ]],
            );
        }

        foreach (self::openRequests($userId) as $request) {
            $date = $request->getAttribute('trip_departure_at');
            $departure = $date === null ? null : CarbonImmutable::parse((string) $date, 'UTC');
            $boundary->offer($request->expires_at);

            $candidates[] = new HomeCandidate(
                CardKind::SeatRequest->value,
                (string) $request->id,
                SeatRequestCardState::forPassenger($request->status, $request->updated_at),
                $departure,
                ['title' => [
                    'driverFirstName' => $request->getAttribute('driver_first_name'),
                    'commitment' => $request->commitment?->value,
                    'dateLocal' => $departure?->setTimezone(self::TIMEZONE)->toDateString(),
                    'pickupLocal' => $departure?->setTimezone(self::TIMEZONE)->format('H:i'),
                    'pickupLabel' => $request->requested_pickup_label,
                ]],
            );
        }

        foreach (self::openOffers($userId) as $offer) {
            $departure = $offer->getAttribute('trip_departure_at') === null ? null : CarbonImmutable::parse((string) $offer->getAttribute('trip_departure_at'), 'UTC');
            $boundary->offer($departure);

            $candidates[] = new HomeCandidate(
                CardKind::SeatOffer->value,
                (string) $offer->id,
                SeatOfferCardState::forPassenger(SeatOfferStatus::Open, SeatOfferSource::tryFrom((string) $offer->getRawOriginal('source')), $offer->updated_at),
                $departure,
                ['title' => [
                    'driverFirstName' => $offer->getAttribute('driver_first_name'),
                    'commitment' => null,
                    'dateLocal' => $departure?->setTimezone(self::TIMEZONE)->toDateString(),
                    'pickupLocal' => $departure?->setTimezone(self::TIMEZONE)->format('H:i'),
                    'pickupLabel' => null,
                ]],
            );
        }

        foreach (self::watching($userId) as $demand) {
            $candidates[] = new HomeCandidate(
                CardKind::Demand->value,
                (string) $demand->id,
                new Card(CardTag::Waiting, PassengerCardReason::WaitingForDriver, 0, null, CardPriority::WATCHING, $demand->updated_at),
                null,
                ['title' => [
                    'originLabel' => $demand->origin_label,
                    'destinationLabel' => $demand->destination_label,
                ]],
            );
        }

        return $candidates;
    }

    /**
     * @return iterable<SeatRequest>
     */
    private static function openRequests(string $userId): iterable
    {
        return SeatRequest::query()
            ->leftJoin('commute_offers', 'commute_offers.id', '=', 'seat_requests.commute_offer_id')
            ->leftJoin('users as drivers', 'drivers.id', '=', 'commute_offers.driver_profile_id')
            ->leftJoin('scheduled_trips', 'scheduled_trips.id', '=', 'seat_requests.scheduled_trip_id')
            ->where('seat_requests.passenger_user_id', $userId)
            ->where(fn ($query) => $query
                ->whereIn('seat_requests.status', [
                    SeatRequestStatus::Pending->value,
                    SeatRequestStatus::Waitlisted->value,
                    SeatRequestStatus::Counteroffered->value,
                ])
                ->orWhere(fn ($answered) => $answered
                    ->whereIn('seat_requests.status', array_map(fn (SeatRequestStatus $status): string => $status->value, MarkSeatRequestSeenAction::ANSWERS))
                    ->whereNull('seat_requests.seen_at')
                    ->where('seat_requests.updated_at', '>=', now()->subDays(self::UNSEEN_DAYS))))
            ->orderBy('seat_requests.created_at')
            ->limit(self::LIMIT)
            ->get([
                'seat_requests.id', 'seat_requests.status', 'seat_requests.commitment', 'seat_requests.expires_at',
                'seat_requests.updated_at', 'seat_requests.requested_pickup_label',
                'drivers.public_first_name as driver_first_name', 'scheduled_trips.departure_at as trip_departure_at',
            ]);
    }

    /**
     * @return iterable<SeatOffer>
     */
    private static function openOffers(string $userId): iterable
    {
        return SeatOffer::query()
            ->join('seat_requests', 'seat_requests.id', '=', 'seat_offers.seat_request_id')
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'seat_offers.scheduled_trip_id')
            ->leftJoin('commute_offers', 'commute_offers.id', '=', 'scheduled_trips.commute_offer_id')
            ->leftJoin('users as drivers', 'drivers.id', '=', 'commute_offers.driver_profile_id')
            ->where('seat_requests.passenger_user_id', $userId)
            ->where('seat_offers.status', SeatOfferStatus::Open->value)
            ->orderBy('scheduled_trips.departure_at')
            ->limit(self::LIMIT)
            ->get([
                'seat_offers.id', 'seat_offers.source', 'seat_offers.updated_at',
                'drivers.public_first_name as driver_first_name', 'scheduled_trips.departure_at as trip_departure_at',
            ]);
    }

    /**
     * @return iterable<CommuteDemand>
     */
    private static function watching(string $userId): iterable
    {
        return CommuteDemand::query()
            ->where('passenger_user_id', $userId)
            ->where('status', CommuteDemandStatus::Active->value)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get(['id', 'origin_label', 'destination_label', 'updated_at']);
    }
}
