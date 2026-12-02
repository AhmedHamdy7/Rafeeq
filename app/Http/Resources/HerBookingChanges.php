<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatMoveStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatMove;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Commute\Support\CarOnDay;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\PassengerMonth;
use App\Domains\Rating\Actions\SubmitRatingAction;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Trip\Support\PlateDay;
use App\Domains\Trip\Support\RideDayTimes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use WeakMap;

final class HerBookingChanges
{
    private const int APPLIED_SHOWN_DAYS = 14;

    /** @var WeakMap<Booking, UnpaidRide|null>|null */
    private static ?WeakMap $unpaid = null;

    /**
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public static function probes(Builder $query): Builder
    {
        return $query
            ->select('bookings.*')
            ->selectSub(SeatMove::query()
                ->select('seat_moves.id')
                ->whereColumn('seat_moves.seat_request_id', 'bookings.seat_request_id')
                ->where('seat_moves.status', SeatMoveStatus::Moved->value)
                ->whereRaw('json_contains(seat_moves.booking_ids, json_quote(bookings.id))')
                ->limit(1), 'probe_seat_move_id')
            ->selectSub(ChangeProposalRider::query()
                ->join('change_proposals', 'change_proposals.id', '=', 'change_proposal_riders.change_proposal_id')
                ->select('change_proposal_riders.id')
                ->whereColumn('change_proposal_riders.passenger_user_id', 'bookings.passenger_user_id')
                ->whereIn('change_proposals.status', [ChangeProposalStatus::Pending->value, ChangeProposalStatus::Applied->value])
                ->limit(1), 'probe_change_rider_id')
            ->selectSub(CommuteVehicleSchedule::query()
                ->join('scheduled_trips', 'scheduled_trips.commute_offer_id', '=', 'commute_vehicle_schedule.commute_offer_id')
                ->whereColumn('scheduled_trips.id', 'bookings.scheduled_trip_id')
                ->selectRaw('count(*)'), 'probe_vehicle_schedule');
    }

    public static function withoutSchedule(Booking $booking): Booking
    {
        $offer = $booking->scheduledTrip?->commuteOffer;

        if ($offer !== null && ! $offer->relationLoaded('vehicleSchedule')) {
            $offer->setRelation('vehicleSchedule', new EloquentCollection);
        }

        return $booking;
    }

    /**
     * @return array{proposalId: string, status: string, response: string|null, effectiveFrom: string|null, newPickupLocal: string|null, newArrivalLocal: string|null, answerBy: string|null}|null
     */
    public static function timeChange(Booking $booking): ?array
    {
        $trip = $booking->scheduledTrip;
        $offer = $trip?->commuteOffer;

        if (self::probedEmpty($booking, 'probe_change_rider_id') || $trip === null || $offer === null || ! in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Completed], true)) {
            return null;
        }

        $commutes = array_values(array_filter([(string) $offer->getKey(), $offer->return_of_commute_id === null ? null : (string) $offer->return_of_commute_id]));

        $rider = ChangeProposalRider::query()
            ->join('change_proposals', 'change_proposals.id', '=', 'change_proposal_riders.change_proposal_id')
            ->where('change_proposal_riders.passenger_user_id', $booking->passenger_user_id)
            ->where(fn ($query) => $query
                ->whereIn('change_proposals.commute_offer_id', $commutes)
                ->orWhereIn('change_proposals.linked_commute_offer_id', $commutes))
            ->where(fn ($query) => $query
                ->where('change_proposals.status', ChangeProposalStatus::Pending->value)
                ->orWhere(fn ($applied) => $applied
                    ->where('change_proposals.status', ChangeProposalStatus::Applied->value)
                    ->where('change_proposal_riders.response', ChangeRiderResponse::Keep->value)
                    ->where('change_proposals.applied_at', '>=', now()->subDays(self::APPLIED_SHOWN_DAYS))
                    ->where('change_proposals.effective_from', '<=', $trip->trip_date->toDateString())))
            ->orderByDesc('change_proposals.created_at')
            ->select('change_proposal_riders.*')
            ->with('changeProposal.commuteOffer.driverProfile.user')
            ->first();

        $proposal = $rider?->changeProposal;

        if ($rider === null || $proposal === null) {
            return null;
        }

        if ($proposal->status === ChangeProposalStatus::Pending) {
            $view = ChangeProposalResource::forPassenger($proposal, $rider);
            $newPickup = $view['myPickup']['newPickupLocal'] ?? null;
            $newArrival = $view['newArrivalLocal'] ?? null;
        } else {
            $newPickup = HomeJourney::for($booking, app(SubmitRatingAction::class), (string) $booking->passenger_user_id)->pickup(null, null)['local'];
            $newArrival = RideDayTimes::local($trip, $trip->promised_arrival_at === null ? null : CarbonImmutable::instance($trip->promised_arrival_at));
        }

        return [
            'proposalId' => (string) $proposal->getKey(),
            'status' => $proposal->status->value,
            'response' => $rider->response->forPassenger(),
            'effectiveFrom' => $proposal->effective_from?->toDateString(),
            'newPickupLocal' => $newPickup === null ? null : (string) $newPickup,
            'newArrivalLocal' => $newArrival === null ? null : (string) $newArrival,
            'answerBy' => $proposal->status === ChangeProposalStatus::Pending ? $rider->answer_by->toIso8601String() : null,
        ];
    }

    /**
     * @return array{id: string, amountPiastres: int, status: string, settleBookingId: string|null, settleDate: string|null, disputeBy: string|null, answerBy: string|null}|null
     */
    public static function unpaid(Booking $booking): ?array
    {
        $ride = self::unpaidRide($booking);

        if ($ride === null) {
            return null;
        }

        $disputeBy = $ride->status === UnpaidRideStatus::Open && $ride->disputed_at === null
            ? ($ride->settleBooking?->scheduledTrip?->departure_at ?? $ride->settle_by)
            : null;

        return [
            'id' => (string) $ride->getKey(),
            'amountPiastres' => (int) $ride->amount_piastres,
            'status' => strtoupper($ride->status->value),
            'settleBookingId' => $ride->settle_booking_id === null ? null : (string) $ride->settle_booking_id,
            'settleDate' => PassengerMonth::settleDate($ride),
            'disputeBy' => $disputeBy === null ? null : CarbonImmutable::instance($disputeBy)->utc()->toIso8601String(),
            'answerBy' => $ride->answer_by?->toIso8601String(),
        ];
    }

    /**
     * One query for the unpaid rides of a page of bookings, so each card needn't ask.
     *
     * @param  iterable<Booking>  $bookings
     */
    public static function primeUnpaid(iterable $bookings): void
    {
        self::$unpaid ??= new WeakMap;

        $ended = collect($bookings)->filter(fn (Booking $booking): bool => in_array($booking->status, [BookingStatus::Completed, BookingStatus::EndedEarly], true));

        if ($ended->isEmpty()) {
            return;
        }

        $rides = UnpaidRide::query()
            ->whereIn('booking_id', $ended->pluck('id'))
            ->with('settleBooking.scheduledTrip')
            ->latest()
            ->get()
            ->unique('booking_id')
            ->keyBy('booking_id');

        foreach ($ended as $booking) {
            self::$unpaid[$booking] = $rides->get($booking->getKey());
        }
    }

    public static function unpaidRide(Booking $booking): ?UnpaidRide
    {
        if (! in_array($booking->status, [BookingStatus::Completed, BookingStatus::EndedEarly], true)) {
            return null;
        }

        self::$unpaid ??= new WeakMap;

        if (! self::$unpaid->offsetExists($booking)) {
            self::$unpaid[$booking] = UnpaidRide::query()
                ->where('booking_id', $booking->getKey())
                ->with('settleBooking.scheduledTrip')
                ->latest()
                ->first();
        }

        return self::$unpaid[$booking];
    }

    /**
     * @return array{fromWeekday: string, toWeekday: string, declinable: bool}|null
     */
    public static function seatMove(Booking $booking): ?array
    {
        if ($booking->seat_request_id === null || self::probedEmpty($booking, 'probe_seat_move_id')) {
            return null;
        }

        $move = SeatMove::query()
            ->where('seat_request_id', $booking->seat_request_id)
            ->where('status', SeatMoveStatus::Moved->value)
            ->whereJsonContains('booking_ids', (string) $booking->getKey())
            ->latest()
            ->first();

        if ($move === null) {
            return null;
        }

        return [
            'fromWeekday' => $move->from_weekday->value,
            'toWeekday' => $move->to_weekday->value,
            'declinable' => $booking->status === BookingStatus::Confirmed && $booking->scheduledTrip?->departure_at?->isFuture() === true,
        ];
    }

    private static function probedEmpty(Booking $booking, string $probe): bool
    {
        return array_key_exists($probe, $booking->getAttributes()) && $booking->getAttribute($probe) === null;
    }

    /**
     * @return array{untilDate: string|null, nextVehicle: array{make: string|null, model: string|null, colour: string|null, plateNumber: string|null, fromDate: string}|null}
     */
    public static function nextCar(Booking $booking): array
    {
        $trip = $booking->scheduledTrip;
        $offer = $trip?->commuteOffer;

        if ($trip === null || $offer === null || ! $offer->relationLoaded('vehicleSchedule')) {
            return ['untilDate' => null, 'nextVehicle' => null];
        }

        $today = CarOnDay::for($offer, $trip);
        $date = $trip->trip_date->toDateString();
        $weekday = Weekday::of($trip->trip_date);

        $next = $offer->vehicleSchedule
            ->filter(fn (CommuteVehicleSchedule $entry): bool => $entry->weekday === $weekday && $entry->from_date->toDateString() > $date && (string) $entry->vehicle_id !== (string) $today?->getKey())
            ->sortBy(fn (CommuteVehicleSchedule $entry): string => $entry->from_date->toDateString())
            ->first();

        if ($next === null || $next->vehicle === null) {
            return ['untilDate' => null, 'nextVehicle' => null];
        }

        return [
            'untilDate' => CarbonImmutable::parse($next->from_date->toDateString())->subDay()->toDateString(),
            'nextVehicle' => [
                'make' => $next->vehicle->make,
                'model' => $next->vehicle->model,
                'colour' => LocalisedLabel::of($next->vehicle->colour),
                'plateNumber' => PlateDay::shows($booking->status, $trip, (string) $booking->getKey()) ? $next->vehicle->plate_number : null,
                'fromDate' => $next->from_date->toDateString(),
            ],
        ];
    }
}
