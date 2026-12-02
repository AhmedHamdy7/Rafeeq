<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Actions\MarkSeatRequestSeenAction;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
     * @param  iterable<object>  $changes
     * @return list<HomeCandidate>
     */
    public static function candidates(?array $journey, ?Card $journeyCard, NextBoundary $boundary, iterable $requests, iterable $offers, iterable $demands, iterable $changes = []): array
    {
        $candidates = [];

        if ($journey !== null && $journeyCard !== null) {
            $departure = isset($journey['departureAt']) ? CarbonImmutable::parse((string) $journey['departureAt']) : null;
            $boundary->offer($departure);

            if (($journey['live'] ?? null) !== null) {
                $boundary->offer(CarbonImmutable::now()->addSeconds(max(1, (int) config('rafeeq.home.etag_live_seconds'))));
            }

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

        foreach ($changes as $row) {
            $updatedAt = $row->updated_at === null ? null : CarbonImmutable::parse((string) $row->updated_at, 'UTC');
            $at = $row->at === null ? null : CarbonImmutable::parse((string) $row->at, 'UTC');

            if ($row->kind === CardKind::ChangeProposal->value) {
                $boundary->offer($at);

                $candidates[] = new HomeCandidate(
                    CardKind::ChangeProposal->value,
                    (string) $row->id,
                    ChangeProposalCardState::forPassenger(ChangeProposalStatus::from((string) $row->status), ChangeRiderResponse::from((string) $row->response), $updatedAt),
                    $at,
                    ['title' => [
                        'driverFirstName' => $row->driver_first_name,
                        'effectiveFrom' => $row->effective_from === null ? null : substr((string) $row->effective_from, 0, 10),
                        'answerBy' => $at?->toIso8601String(),
                    ]],
                );

                continue;
            }

            if ($journey !== null && (string) $row->booking_id === (string) ($journey['id'] ?? '')) {
                continue;
            }

            $candidates[] = new HomeCandidate(
                CardKind::UnpaidEntry->value,
                (string) $row->id,
                $row->status === UnpaidRideStatus::Open->value && $row->disputed_at === null
                    ? new Card(CardTag::NeedsYou, PassengerCardReason::UnpaidReported, 3, null, CardPriority::NEEDS_YOU, $updatedAt)
                    : new Card(CardTag::Waiting, PassengerCardReason::UnpaidReported, 3, CardStep::Checking, CardPriority::WAITING, $updatedAt),
                $at,
                ['title' => [
                    'driverFirstName' => $row->driver_first_name,
                    'bookingId' => (string) $row->booking_id,
                    'amountPiastres' => (int) $row->amount_piastres,
                    'settleDate' => $row->settle_date !== null
                        ? substr((string) $row->settle_date, 0, 10)
                        : $at?->setTimezone(self::TIMEZONE)->toDateString(),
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
     * Her time changes waiting for an answer and her unpaid rides, in one query.
     *
     * @return list<object>
     */
    public static function changes(string $userId): array
    {
        $proposals = DB::table('change_proposal_riders')
            ->join('change_proposals', 'change_proposals.id', '=', 'change_proposal_riders.change_proposal_id')
            ->leftJoin('commute_offers', 'commute_offers.id', '=', 'change_proposals.commute_offer_id')
            ->leftJoin('users as drivers', 'drivers.id', '=', 'commute_offers.driver_profile_id')
            ->where('change_proposal_riders.passenger_user_id', $userId)
            ->where('change_proposals.status', ChangeProposalStatus::Pending->value)
            ->whereNull('change_proposal_riders.closed_at')
            ->selectRaw("'change_proposal' as kind, change_proposal_riders.change_proposal_id as id, null as booking_id, change_proposals.status as status, change_proposal_riders.response as response, change_proposal_riders.answer_by as `at`, change_proposal_riders.updated_at as updated_at, change_proposals.effective_from as effective_from, null as amount_piastres, null as settle_date, drivers.public_first_name as driver_first_name, null as disputed_at")
            ->limit(self::LIMIT);

        $unpaid = DB::table('unpaid_rides')
            ->leftJoin('users as drivers', 'drivers.id', '=', 'unpaid_rides.driver_user_id')
            ->leftJoin('bookings as settle', 'settle.id', '=', 'unpaid_rides.settle_booking_id')
            ->leftJoin('scheduled_trips as settle_trips', 'settle_trips.id', '=', 'settle.scheduled_trip_id')
            ->where('unpaid_rides.passenger_user_id', $userId)
            ->whereIn('unpaid_rides.status', [UnpaidRideStatus::Open->value, UnpaidRideStatus::OnHold->value])
            ->selectRaw("'unpaid_entry' as kind, unpaid_rides.id as id, unpaid_rides.booking_id as booking_id, unpaid_rides.status as status, null as response, unpaid_rides.settle_by as `at`, unpaid_rides.updated_at as updated_at, null as effective_from, unpaid_rides.amount_piastres as amount_piastres, settle_trips.trip_date as settle_date, drivers.public_first_name as driver_first_name, unpaid_rides.disputed_at as disputed_at")
            ->limit(self::LIMIT);

        return $proposals->unionAll($unpaid)->get()->all();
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
