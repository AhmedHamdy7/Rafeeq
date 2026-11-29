<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\BookingRules;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Booking\Support\WaitlistEligibility;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Support\Outbox;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Trip\Enums\TripSessionStatus;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\PickupReachability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class OfferSeatToWaitlistAction
{
    public function closeUnreachable(PickupReachability $reachability): int
    {
        $open = SeatOffer::query()
            ->open()
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->whereIn('id', TripSession::query()
                    ->whereIn('current_status', TripSessionStatus::underwayValues())
                    ->select('scheduled_trip_id'))
                ->select('id'))
            ->with('seatRequest', 'scheduledTrip.commuteOffer.locations', 'scheduledTrip.tripSession')
            ->get();

        $closed = 0;

        foreach ($open as $offer) {
            $request = $offer->seatRequest;
            $trip = $offer->scheduledTrip;

            if ($request === null || $trip === null) {
                continue;
            }

            $pickup = new Coordinate(
                (float) $request->requested_pickup_lat,
                (float) $request->requested_pickup_lng,
            );

            if ($reachability->isReachable($trip, $pickup)) {
                continue;
            }

            $offer->forceFill([
                'status' => SeatOfferStatus::Ineligible->value,
                'closed_at' => now(),
                'closed_reason' => SeatOfferClosedReason::CarPassed->value,
            ])->save();

            SeatOfferClosure::announce($offer);

            $closed++;
        }

        return $closed;
    }

    public function forTrip(ScheduledTrip $trip, int $seatsFreed): int
    {
        if ($seatsFreed < 1) {
            return 0;
        }

        $release = (string) Str::ulid();
        $changes = new CardChanges;

        $offered = $this->offerEveryone($trip, $seatsFreed, $release, SeatOfferScope::OneDate, null, $changes);

        if ($offered > 0) {
            $this->announce($trip, $seatsFreed, $release, "seat.opened:{$release}");
        }

        $changes->flush();

        return $offered;
    }

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     */
    public function forWeekday(Collection $trips, SeatOfferScope $scope, int $seats, ?SeatRequest $headStart = null, ?string $release = null, SeatOfferSource $source = SeatOfferSource::SeatFreed): string
    {
        $release ??= (string) Str::ulid();
        $changes = new CardChanges;
        $first = $trips->sortBy('trip_date')->first();

        foreach ($trips as $trip) {
            $until = $headStart === null ? null : $this->headStartUntil($trip);

            $offered = $until !== null && WaitlistEligibility::isWaitingFor($headStart, $trip) && $headStart->seats <= $seats
                ? (int) $this->offer($trip, $headStart, $release, $this->scopeFor($headStart, $scope), $first, $changes, $until, $source)
                : $this->offerEveryone($trip, $seats, $release, $scope, $first, $changes);

            if ($offered > 0) {
                $this->announce($trip, $seats, $release, "seat.opened:{$release}:{$trip->getKey()}");
            }
        }

        $changes->flush();

        return $release;
    }

    public function widen(SeatOffer $offer, CardChanges $changes): int
    {
        if (! $offer->hasHeadStart()) {
            return 0;
        }

        $offer->forceFill(['widened_at' => now()])->save();

        $trip = ScheduledTrip::query()->with('commuteOffer.driverProfile.user')->find($offer->scheduled_trip_id);

        if ($trip === null || $trip->departure_at->isPast()) {
            return 0;
        }

        $free = (int) $trip->seats_total - (int) $trip->seats_taken;

        $changes->add(
            (string) SeatRequest::query()->whereKey($offer->seat_request_id)->value('passenger_user_id'),
            CardKind::SeatOffer,
            (string) $offer->getKey(),
        );

        $first = $offer->from_date === null ? $trip : ScheduledTrip::query()
            ->where('commute_offer_id', $trip->commute_offer_id)
            ->where('trip_date', $offer->from_date)
            ->first() ?? $trip;

        return $this->offerEveryone($trip, $free, (string) $offer->release_event_id, $offer->scope, $first, $changes, (string) $offer->seat_request_id);
    }

    private function offerEveryone(ScheduledTrip $trip, int $seatsFree, string $release, SeatOfferScope $scope, ?ScheduledTrip $first, CardChanges $changes, ?string $except = null): int
    {
        if ($seatsFree < 1) {
            return 0;
        }

        $eligible = WaitlistEligibility::requestsForTrip($trip, $seatsFree)->with('passenger')->get();
        $offered = 0;

        foreach ($eligible as $request) {
            if ((string) $request->getKey() === $except) {
                continue;
            }

            $offered += $this->offer($trip, $request, $release, $this->scopeFor($request, $scope), $first, $changes) ? 1 : 0;
        }

        return $offered;
    }

    private function offer(ScheduledTrip $trip, SeatRequest $request, string $release, SeatOfferScope $scope, ?ScheduledTrip $first, CardChanges $changes, ?CarbonImmutable $headStartUntil = null, SeatOfferSource $source = SeatOfferSource::SeatFreed): bool
    {
        if (SeatOffer::hasLiveOfferFor((string) $trip->getKey(), (string) $request->getKey())) {
            return false;
        }

        $id = (string) Str::ulid();

        $inserted = SeatOffer::query()->insertOrIgnore([
            'id' => $id,
            'scheduled_trip_id' => $trip->getKey(),
            'seat_request_id' => $request->getKey(),
            'status' => SeatOfferStatus::Open->value,
            'source' => $source->value,
            'scope' => $scope->value,
            'weekday' => $scope === SeatOfferScope::EveryWeekday ? Weekday::of($trip->trip_date)->value : null,
            'from_date' => $scope === SeatOfferScope::EveryWeekday ? ($first ?? $trip)->trip_date->toDateString() : null,
            'head_start_until' => $headStartUntil,
            'release_event_id' => $release,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        $changes->add((string) $request->passenger_user_id, CardKind::SeatOffer, $id);

        $request->loadMissing('passenger');
        $trip->loadMissing('commuteOffer.driverProfile.user');

        if ($request->passenger !== null && $source !== SeatOfferSource::DriverResume) {
            Notifier::send($request->passenger, NotificationType::SeatOffered, params: [
                'name' => $trip->commuteOffer?->driverProfile?->user?->public_first_name ?? '',
                'date' => ($first ?? $trip)->trip_date->toFormattedDateString(),
            ], data: [
                'offerId' => $id,
                'offerGroupId' => $release,
                'scope' => $scope->value,
                'tripId' => $trip->getKey(),
                'commuteId' => $trip->commute_offer_id,
            ], dedupeKey: "seat_offered:{$release}:{$request->getKey()}");
        }

        return true;
    }

    private function scopeFor(SeatRequest $request, SeatOfferScope $scope): SeatOfferScope
    {
        return $scope === SeatOfferScope::EveryWeekday
            && $request->commitment === SeatRequestCommitment::EveryWeek
            && $request->scheduled_trip_id === null
                ? SeatOfferScope::EveryWeekday
                : SeatOfferScope::OneDate;
    }

    private function headStartUntil(ScheduledTrip $trip): ?CarbonImmutable
    {
        $until = CarbonImmutable::now()->addMinutes(BookingRules::swapOfferWaitMinutes());
        $widen = CarbonImmutable::parse($trip->departure_at)->subHours(BookingRules::swapOfferWidenHoursBefore());

        $until = $until->min($widen);

        return $until->isFuture() ? $until : null;
    }

    private function announce(ScheduledTrip $trip, int $seats, string $release, string $dedupeKey): void
    {
        Outbox::record(
            OutboxEventType::SeatOpened,
            Outbox::occurrenceChannel((string) $trip->getKey()),
            [
                'occurrenceId' => (string) $trip->getKey(),
                'commuteId' => (string) $trip->commute_offer_id,
                'seatCount' => $seats,
                'releaseEventId' => $release,
            ],
            dedupeKey: $dedupeKey,
        );
    }
}
