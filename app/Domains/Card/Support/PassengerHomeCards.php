<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Actions\MarkSeatRequestSeenAction;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Matching\Models\CommuteDemand;
use Carbon\CarbonImmutable;

final class PassengerHomeCards
{
    private const int LIMIT = 20;

    private const int UNSEEN_DAYS = 14;

    private const string TIMEZONE = 'Africa/Cairo';

    /**
     * @param  array<string, mixed>|null  $journey
     * @param  iterable<SeatRequest>  $requests
     * @param  iterable<SeatRequest>  $offers
     * @param  iterable<CommuteDemand>  $demands
     * @return list<HomeCandidate>
     */
    public static function candidates(?array $journey, ?Card $journeyCard, NextBoundary $boundary, iterable $requests, iterable $offers, iterable $demands): array
    {
        $candidates = [];

        if ($journey !== null && $journeyCard !== null) {
            $departure = isset($journey['departureAt']) ? CarbonImmutable::parse((string) $journey['departureAt']) : null;
            $boundary->offer($departure);

            $candidates[] = new HomeCandidate(
                CardKind::Booking->value,
                (string) $journey['id'],
                $journeyCard,
                $departure,
                ['title' => [
                    'driverFirstName' => $journey['driver']['publicFirstName'] ?? null,
                    'commitment' => ($journey['isOneRide'] ?? false) ? 'one_ride' : 'every_week',
                    'dateLocal' => isset($journey['departureLocal']) ? substr((string) $journey['departureLocal'], 0, 10) : null,
                    'pickupLocal' => isset($journey['pickup']['local']) ? substr((string) $journey['pickup']['local'], 11, 5) : null,
                    'pickupLabel' => $journey['pickup']['label'] ?? null,
                    'daysMask' => isset($journey['daysMask']) ? (int) $journey['daysMask'] : null,
                    'direction' => $journey['direction'] ?? null,
                    'pickupEtaAt' => $journey['live']['pickupEtaAt'] ?? null,
                    'alternativesCount' => $journey['alternativesCount'] ?? null,
                    'waitedMinutes' => $journey['noShow']['waitedMinutes'] ?? null,
                    'pausedFrom' => $journey['pausedFrom'] ?? null,
                ]],
            );
        }

        foreach ($requests as $request) {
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
                    'daysMask' => $request->requested_days_mask === null ? null : (int) $request->requested_days_mask,
                    'direction' => $request->getAttribute('commute_direction'),
                    'pickupEtaAt' => null,
                    'alternativesCount' => null,
                    'waitedMinutes' => null,
                    'pausedFrom' => null,
                ]],
            );
        }

        foreach ($offers as $offer) {
            $departure = $offer->getAttribute('offer_departure_at') === null ? null : CarbonImmutable::parse((string) $offer->getAttribute('offer_departure_at'), 'UTC');
            $boundary->offer($departure);

            $candidates[] = new HomeCandidate(
                CardKind::SeatOffer->value,
                (string) $offer->getAttribute('offer_id'),
                SeatOfferCardState::forPassenger(SeatOfferStatus::Open, SeatOfferSource::tryFrom((string) $offer->getAttribute('offer_source')), CarbonImmutable::parse((string) $offer->getAttribute('offer_updated_at'), 'UTC')),
                $departure,
                ['title' => [
                    'driverFirstName' => $offer->getAttribute('driver_first_name'),
                    'commitment' => null,
                    'dateLocal' => $departure?->setTimezone(self::TIMEZONE)->toDateString(),
                    'pickupLocal' => $departure?->setTimezone(self::TIMEZONE)->format('H:i'),
                    'pickupLabel' => null,
                    'seatRequestId' => (string) $offer->id,
                ]],
            );
        }

        foreach ($demands as $demand) {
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
     * @return array{requests: list<SeatRequest>, offers: list<SeatRequest>, extra: SeatRequest|null}
     */
    public static function asks(string $userId, ?string $extraRequestId = null): array
    {
        $answers = array_map(fn (SeatRequestStatus $status): string => $status->value, MarkSeatRequestSeenAction::ANSWERS);
        $open = [SeatRequestStatus::Pending->value, SeatRequestStatus::Waitlisted->value, SeatRequestStatus::Counteroffered->value];

        $rows = SeatRequest::query()
            ->leftJoin('seat_offers as offers', fn ($join) => $join
                ->on('offers.seat_request_id', '=', 'seat_requests.id')
                ->where('offers.status', SeatOfferStatus::Open->value))
            ->leftJoin('scheduled_trips as offer_trips', 'offer_trips.id', '=', 'offers.scheduled_trip_id')
            ->leftJoin('commute_offers', 'commute_offers.id', '=', 'seat_requests.commute_offer_id')
            ->leftJoin('users as drivers', 'drivers.id', '=', 'commute_offers.driver_profile_id')
            ->leftJoin('scheduled_trips', 'scheduled_trips.id', '=', 'seat_requests.scheduled_trip_id')
            ->where('seat_requests.passenger_user_id', $userId)
            ->where(fn ($query) => $query
                ->whereIn('seat_requests.status', $open)
                ->orWhere(fn ($answered) => $answered
                    ->whereIn('seat_requests.status', $answers)
                    ->whereNull('seat_requests.seen_at')
                    ->where('seat_requests.updated_at', '>=', now()->subDays(self::UNSEEN_DAYS)))
                ->orWhereNotNull('offers.id')
                ->when($extraRequestId !== null, fn ($extra) => $extra->orWhere('seat_requests.id', $extraRequestId)))
            ->orderBy('seat_requests.created_at')
            ->orderBy('seat_requests.id')
            ->orderBy('offers.id')
            ->limit(self::LIMIT * 2)
            ->get([
                'seat_requests.*',
                'drivers.public_first_name as driver_first_name',
                'commute_offers.direction as commute_direction',
                'scheduled_trips.departure_at as trip_departure_at',
                'offers.id as offer_id',
                'offers.source as offer_source',
                'offers.updated_at as offer_updated_at',
                'offer_trips.departure_at as offer_departure_at',
            ]);

        $requests = [];
        $offers = [];
        $extra = null;
        $cutoff = now()->subDays(self::UNSEEN_DAYS);

        foreach ($rows as $row) {
            $status = $row->status->value;

            if ($row->id === $extraRequestId) {
                $extra ??= $row;
            }

            if (! isset($requests[$row->id]) && count($requests) < self::LIMIT && (in_array($status, $open, true)
                || (in_array($status, $answers, true) && $row->seen_at === null && $row->updated_at >= $cutoff))) {
                $requests[$row->id] = $row;
            }

            if ($row->getAttribute('offer_id') !== null && count($offers) < self::LIMIT) {
                $offers[] = $row;
            }
        }

        usort($offers, fn (SeatRequest $a, SeatRequest $b): int => strcmp((string) $a->getAttribute('offer_departure_at'), (string) $b->getAttribute('offer_departure_at')));

        return ['requests' => array_values($requests), 'offers' => $offers, 'extra' => $extra];
    }
}
