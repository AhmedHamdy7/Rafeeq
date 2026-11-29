<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Actions\CancelBookingAction;
use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\BookingActorType;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\FitLevel;
use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Booking\Support\FreeCancel;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Booking\Support\SuggestedStop;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Enums\TripCancelledBy;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\ChangeTemplate;
use App\Domains\Commute\Support\ChangeTerms;
use App\Domains\Commute\Support\ComputedDeparture;
use App\Domains\Commute\Support\DepartureTimeCalculator;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\AreaRegistry;
use App\Domains\Group\Enums\GroupLeaveReason;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Group\Support\StopRiding;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ApplyChangeProposalAction
{
    public function __construct(
        private CloseChangeAnswersAction $answers,
        private BuildNavigationItineraryAction $itinerary,
        private ComputedDeparture $departure,
        private SaveCommuteScheduleAction $schedule,
        private GenerateScheduledTripsAction $generate,
        private CancelBookingAction $cancel,
        private OfferSeatToWaitlistAction $offerSeat,
        private GeoQueryEngine $geo,
    ) {}

    public function due(): int
    {
        $applied = 0;

        $ids = ChangeProposal::query()
            ->where('status', ChangeProposalStatus::Pending->value)
            ->where('effective_from', '<=', CarbonImmutable::now('Africa/Cairo')->toDateString())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $applied += $this->execute((string) $id) ? 1 : 0;
        }

        return $applied;
    }

    public function execute(string $proposalId): bool
    {
        $this->answers->close($proposalId, now: true);

        return DB::transaction(fn () => CardChanges::batch(function () use ($proposalId): bool {
            $proposal = ChangeProposal::query()->whereKey($proposalId)->lock('for update skip locked')->first();

            if ($proposal === null || ! $proposal->status->canTransitionTo(ChangeProposalStatus::Applied)) {
                return false;
            }

            $terms = ChangeTerms::fromProposal($proposal);
            $changes = new CardChanges;
            $plans = [];

            foreach ($terms->legs as $direction => $leg) {
                $plans[$direction] = [
                    'leg' => $leg,
                    'current' => $terms->currentMask($leg),
                    'new' => $terms->newMask($leg),
                    'changed' => $terms->changedMask($leg),
                ];
            }

            foreach ($plans as $plan) {
                $this->rewriteTemplate($terms, $plan['leg']);
            }

            if ($terms->pickupPoints !== null) {
                $this->replacePickups($terms->offer, $terms->pickupPoints);
            }

            foreach ($plans as $plan) {
                $this->rewriteTrips($terms, $plan['leg'], $plan['new'], $plan['changed'], $changes);
            }

            $riders = $proposal->riders()->with('passenger')->get();
            $leavers = $riders->where('response', ChangeRiderResponse::Leave);

            $this->letLeaversGo($terms, $leavers, $changes);

            foreach ($plans as $plan) {
                $this->dropKeepersDays($plan['leg'], $plan['current'] & ~$plan['new']);
                $this->tellTheWaitingList($proposal, $plan['leg'], $leavers->pluck('passenger_user_id')->all(), $plan['current'] & ~$plan['new'], $changes);
            }

            if ($terms->pickupPoints !== null) {
                $this->refreshSuggestedStops($terms->offer->refresh());
            }

            $proposal->forceFill([
                'status' => ChangeProposalStatus::Applied->value,
                'applied_at' => now(),
            ])->save();

            $this->tellKeepersAndDriver($proposal, $riders->where('response', ChangeRiderResponse::Keep), $changes);

            $changes->flush();

            return true;
        }));
    }

    private function rewriteTemplate(ChangeTerms $terms, CommuteOffer $leg): void
    {
        $rows = ChangeTemplate::rows($terms, $leg);
        $existing = $leg->weekdaySchedules->keyBy('weekday_bit');
        $keep = $rows->pluck('weekday_bit')->map(fn ($bit): int => (int) $bit)->all();

        CommuteWeekdaySchedule::query()
            ->where('commute_offer_id', $leg->getKey())
            ->whereNotIn('weekday_bit', $keep)
            ->delete();

        foreach ($rows as $row) {
            $current = $existing->get($row->weekday_bit);

            if ($current === null) {
                $row->commute_offer_id = $leg->getKey();
                $row->save();

                continue;
            }

            $current->forceFill($row->only(['departure_time', 'promised_arrival_time', 'promised_departure_time', 'estimated_arrival_time']))->save();
        }

        $saved = CommuteWeekdaySchedule::query()->where('commute_offer_id', $leg->getKey())->get();

        $leg->schedule()->update([
            'days_mask' => DaysMask::fromBitList($saved->pluck('weekday_bit')->map(fn ($bit): int => (int) $bit)->all())->value,
            'departure_time' => $saved->min('departure_time'),
        ]);

        $leg->unsetRelation('weekdaySchedules')->unsetRelation('schedule');

        if (($leg->isReturn() && $terms->leaveAt !== null) || (! $leg->isReturn() && $terms->arriveBy !== null)) {
            $this->schedule->refreshEstimates($leg);
        }

        $leg->touch();
    }

    /**
     * @param  list<array<string, mixed>>  $points
     */
    private function replacePickups(CommuteOffer $offer, array $points): void
    {
        CommuteLocation::query()
            ->where('commute_offer_id', $offer->getKey())
            ->where('type', CommuteLocationType::Pickup->value)
            ->delete();

        $sequence = 1;

        foreach ($points as $point) {
            $coordinate = new Coordinate((float) $point['lat'], (float) $point['lng']);
            $location = new CommuteLocation;
            $location->fill([
                'commute_offer_id' => $offer->getKey(),
                'type' => CommuteLocationType::Pickup->value,
                'point' => $coordinate,
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'address' => $point['address'] ?? $point['label'] ?? null,
                'sequence' => $sequence++,
                ...app(AreaRegistry::class)->columns($point, $coordinate),
            ]);
            $location->save();
        }

        $offer->unsetRelation('locations');
    }

    private function rewriteTrips(ChangeTerms $terms, CommuteOffer $leg, int $newMask, int $changed, CardChanges $changes): void
    {
        $leg = $leg->fresh(['weekdaySchedules', 'schedule']);
        $timezone = $leg->schedule?->timezone ?? 'Africa/Cairo';

        $trips = ScheduledTrip::query()
            ->where('commute_offer_id', $leg->getKey())
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('trip_date', '>=', $terms->effectiveFrom)
            ->orderBy('trip_date')
            ->get();

        foreach ($trips as $trip) {
            $bit = DaysMask::bitForDate($trip->trip_date);

            if (($newMask & $bit) === 0) {
                $this->dropDay($trip, $changes);

                continue;
            }

            if (($changed & $bit) !== 0 && $this->timesMove($terms, $leg)) {
                $this->retime($trip, $leg, $leg->weekdaySchedules->firstWhere('weekday_bit', $bit), $timezone);
            }

            if (($changed & $bit) !== 0) {
                $this->itinerary->bump((string) $trip->getKey());

                Booking::query()
                    ->where('scheduled_trip_id', $trip->getKey())
                    ->where('status', BookingStatus::Confirmed->value)
                    ->get()
                    ->each(function (Booking $booking) use ($changes): void {
                        FreeCancel::rememberAgreedPickup($booking);
                        $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey());
                    });
            }
        }

        $schedule = $leg->schedule;

        if ($schedule !== null && $schedule->generated_until !== null && $schedule->generated_until->toDateString() >= $terms->effectiveFrom) {
            $schedule->forceFill(['generated_until' => CarbonImmutable::parse($terms->effectiveFrom)->subDay()->toDateString()])->save();
            $this->generate->execute($leg->fresh(['schedule', 'weekdaySchedules', 'locations', 'vehicle']));
        }
    }

    private function timesMove(ChangeTerms $terms, CommuteOffer $leg): bool
    {
        return $leg->isReturn() ? $terms->leaveAt !== null : $terms->arriveBy !== null;
    }

    private function retime(ScheduledTrip $trip, CommuteOffer $leg, ?CommuteWeekdaySchedule $row, string $timezone): void
    {
        if ($row === null) {
            return;
        }

        $date = $trip->trip_date->toDateString();

        if ($leg->isReturn()) {
            $leave = (string) ($row->promised_departure_time ?? $row->departure_time);
            $at = DepartureTimeCalculator::toUtc($date, $leave, $timezone);

            $trip->forceFill([
                'departure_at' => $at,
                'departure_local' => $date.' '.$leave,
                'promised_departure_at' => $at,
            ])->save();

            $trip->forceFill([
                'estimated_arrival_at' => $this->departure->arrivalForTrip($trip->refresh())
                    ?? CarbonImmutable::instance($at)->addSeconds((int) $leg->route_duration_seconds),
            ])->save();

            return;
        }

        $arrival = $row->promised_arrival_time === null ? null : DepartureTimeCalculator::toUtc($date, (string) $row->promised_arrival_time, $timezone);
        $departure = DepartureTimeCalculator::toUtc($date, (string) $row->departure_time, $timezone);

        $trip->forceFill([
            'promised_arrival_at' => $arrival,
            'estimated_arrival_at' => $arrival,
            'departure_at' => $departure,
            'departure_local' => $date.' '.$row->departure_time,
        ])->save();

        if ($row->departure_is_computed && $arrival !== null) {
            $computed = $this->departure->forTrip($trip->refresh());

            if ($computed !== null) {
                $trip->forceFill([
                    'departure_at' => $computed,
                    'departure_local' => $computed->setTimezone($timezone)->format('Y-m-d H:i:s'),
                ])->save();
            }
        }
    }

    private function dropDay(ScheduledTrip $trip, CardChanges $changes): void
    {
        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->orderBy('id')
            ->get();

        foreach ($bookings as $booking) {
            $this->cancel->freely($booking, BookingStatus::CancelledByDriver, BookingActorType::System, null, CancelCode::ScheduleChanged->value, CancelCode::ScheduleChanged);
            $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey());
        }

        $trip->refresh()->forceFill([
            'status' => ScheduledTripStatus::Cancelled->value,
            'cancelled_reason' => CancelCode::ScheduleChanged->value,
            'cancelled_by' => TripCancelledBy::Driver->value,
            'seats_taken' => 0,
        ])->save();

        SeatOfferClosure::closeOnTrips([(string) $trip->getKey()], SeatOfferClosedReason::DayCancelled);
    }

    /**
     * @param  Collection<int, ChangeProposalRider>  $leavers
     */
    private function letLeaversGo(ChangeTerms $terms, Collection $leavers, CardChanges $changes): void
    {
        $commuteIds = array_map(fn (CommuteOffer $leg): string => (string) $leg->getKey(), array_values($terms->legs));
        $freed = [];

        foreach ($leavers as $leaver) {
            $bookings = StopRiding::bookingsAfter((string) $leaver->passenger_user_id, $commuteIds, CarbonImmutable::parse($terms->effectiveFrom)->subDay()->toDateString());

            foreach ($bookings as $booking) {
                $this->cancel->freely($booking, BookingStatus::CancelledByPassenger, BookingActorType::Passenger, (string) $leaver->passenger_user_id, CancelCode::TimeChangeLeft->value, CancelCode::TimeChangeLeft);
                $changes->add((string) $leaver->passenger_user_id, CardKind::Booking, (string) $booking->getKey());

                $trip = $booking->scheduledTrip;
                $freed[(string) $trip->commute_offer_id][Weekday::of($trip->trip_date)->value][(string) $trip->getKey()] = max(
                    (int) $booking->seats_reserved,
                    $freed[(string) $trip->commute_offer_id][Weekday::of($trip->trip_date)->value][(string) $trip->getKey()] ?? 0,
                );
            }

            StopRiding::endMemberships((string) $leaver->passenger_user_id, $commuteIds, $leaver->last_ride_date?->toDateString(), GroupLeaveReason::TimesChanged, $changes);
        }

        foreach ($freed as $days) {
            foreach ($days as $trips) {
                $rows = ScheduledTrip::query()->whereIn('id', array_keys($trips))->orderBy('trip_date')->get();

                $this->offerSeat->forWeekday($rows, SeatOfferScope::EveryWeekday, max($trips));
            }
        }
    }

    private function dropKeepersDays(CommuteOffer $leg, int $dropped): void
    {
        if ($dropped === 0) {
            return;
        }

        GroupMember::query()
            ->whereIn('commute_group_id', CommuteGroup::query()->where('commute_offer_id', $leg->getKey())->select('id'))
            ->whereIn('status', [GroupMemberStatus::Active->value, GroupMemberStatus::NoticeGiven->value])
            ->whereNotNull('committed_days_mask')
            ->get()
            ->each(fn (GroupMember $member) => $member->forceFill(['committed_days_mask' => $member->committed_days_mask & ~$dropped])->save());

        WaitlistEntry::query()
            ->where('commute_offer_id', $leg->getKey())
            ->whereIn('weekday', array_map(fn (Weekday $day): string => $day->value, Weekday::inMask($dropped)))
            ->delete();
    }

    /**
     * @param  list<string>  $leaverIds
     */
    private function tellTheWaitingList(ChangeProposal $proposal, CommuteOffer $leg, array $leaverIds, int $dropped, CardChanges $changes): void
    {
        $waiting = SeatRequest::query()
            ->where('commute_offer_id', $leg->getKey())
            ->where('status', SeatRequestStatus::Waitlisted->value)
            ->whereNotIn('passenger_user_id', $leaverIds)
            ->with('passenger')
            ->get();

        $driver = (string) User::query()->whereKey($leg->driver_profile_id)->value('public_first_name');

        foreach ($waiting as $request) {
            $changes->add((string) $request->passenger_user_id, CardKind::SeatRequest, (string) $request->getKey());

            if ($request->passenger === null) {
                continue;
            }

            Notifier::send($request->passenger, NotificationType::WaitlistTermsChanged, [
                'name' => $driver,
                'date' => $proposal->effective_from->toDateString(),
            ], [
                'commuteId' => (string) $leg->getKey(),
                'seatRequestId' => (string) $request->getKey(),
                'changeProposalId' => (string) $proposal->getKey(),
                'effectiveFrom' => $proposal->effective_from->toDateString(),
            ], dedupeKey: "waitlist_terms_changed:{$proposal->getKey()}:{$request->passenger_user_id}");
        }
    }

    /**
     * @param  Collection<int, ChangeProposalRider>  $keepers
     */
    private function tellKeepersAndDriver(ChangeProposal $proposal, Collection $keepers, CardChanges $changes): void
    {
        $driver = User::query()->find($proposal->commuteOffer?->driver_profile_id);
        $changes->add((string) $driver?->getKey(), CardKind::ChangeProposal, (string) $proposal->getKey());

        foreach ($keepers as $keeper) {
            $changes->add((string) $keeper->passenger_user_id, CardKind::ChangeProposal, (string) $proposal->getKey());

            if ($keeper->passenger === null) {
                continue;
            }

            Notifier::send($keeper->passenger, NotificationType::TimeChangeApplied, [
                'name' => (string) $driver?->public_first_name,
            ], [
                'changeProposalId' => (string) $proposal->getKey(),
                'commuteId' => (string) $proposal->commute_offer_id,
            ], dedupeKey: "time_change_applied:{$proposal->getKey()}:{$keeper->passenger_user_id}");
        }

        if ($driver !== null) {
            Notifier::send($driver, NotificationType::TimeChangeApplied, [], [
                'changeProposalId' => (string) $proposal->getKey(),
                'commuteId' => (string) $proposal->commute_offer_id,
            ], wording: 'time_change_applied_driver', dedupeKey: "time_change_applied:{$proposal->getKey()}:{$driver->getKey()}");
        }
    }

    private function refreshSuggestedStops(CommuteOffer $offer): void
    {
        $offer->load('locations');

        SeatRequest::query()
            ->where('commute_offer_id', $offer->getKey())
            ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Counteroffered->value])
            ->where(fn ($query) => $query->whereNull('fit_level')->orWhere('fit_level', '!=', FitLevel::Fits->value))
            ->whereNotNull('requested_pickup_lat')
            ->whereNotNull('requested_dropoff_lat')
            ->get()
            ->each(function (SeatRequest $request) use ($offer): void {
                $request->forceFill([
                    'suggested_stop' => SuggestedStop::for(
                        $this->geo,
                        $offer,
                        new Coordinate((float) $request->requested_pickup_lat, (float) $request->requested_pickup_lng),
                        new Coordinate((float) $request->requested_dropoff_lat, (float) $request->requested_dropoff_lng),
                    ),
                ])->save();
            });
    }
}
