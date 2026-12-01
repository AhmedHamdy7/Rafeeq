<?php

namespace App\Domains\Driver\Actions;

use App\Domains\Booking\Actions\DisplaceConfirmedBookingsAction;
use App\Domains\Booking\Actions\SeatMoveAction;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Actions\CreateCommuteOfferAction;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteVehicleSchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CarOnDay;
use App\Domains\Driver\Enums\VehicleRejectedItem;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Support\DuplicateDetector;
use App\Domains\Driver\Support\SeatPlan;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Adding, editing and selecting a vehicle (Chapter 3 §7, §16 story 5).
 *
 * A driver may keep several vehicles and exactly one is active; commutes use
 * whichever is active at the time. That constraint is enforced by a generated
 * column plus a unique index — not by this class — so two requests racing to
 * activate different vehicles cannot both win. What this class does is make
 * the switch atomic, so there is no moment with none active either.
 */
final readonly class ManageVehicleAction
{
    public function __construct(
        private SeatMoveAction $seatMoves,
        private ClearVehicleRejectionAction $clearRejection,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  already validated upstream
     */
    public function create(DriverProfile $profile, array $attributes): Vehicle
    {
        // Wider than `assertEditable` on purpose: an APPROVED driver must be able to add a
        // replacement car, which is the whole of vehicle replacement. See the state machine.
        DriverApplicationState::assertMayAddVehicle($profile->status);

        $limit = (int) config('rafeeq.driver.maximum_vehicles_per_driver');

        if ($profile->vehicles()->count() >= $limit) {
            throw DomainException::of(ErrorCode::VehicleLimitReached);
        }

        if (filled($attributes['plateNumber'] ?? null)) {
            $this->assertPlateIsFree($attributes['plateNumber']);
        }

        return DB::transaction(function () use ($profile, $attributes): Vehicle {
            $vehicle = new Vehicle;

            $vehicle->fill($this->columns($attributes));
            $vehicle->driver_profile_id = $profile->user_id;
            $vehicle->save();

            /*
             * The first vehicle becomes active on its own: a driver with one car and no active
             * vehicle could not publish anything, and would have no idea why.
             *
             * 🔴 Deliberately NOT through `activate()`. That method now refuses an unapproved
             * vehicle — which is right for a replacement and wrong here, because a brand-new
             * vehicle is unapproved by definition and this is the moment it is created. It is also
             * a different operation: there is nothing to deactivate and no commute to move.
             *
             * Being active is not permission to drive. `usableVehicle()` requires approved AND
             * active at publish and at trip start, so the flag on its own carries her nowhere.
             */
            if ($profile->vehicles()->where('is_active', true)->doesntExist()) {
                $vehicle->forceFill(['is_active' => true])->save();
            }

            return $vehicle->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(DriverProfile $profile, Vehicle $vehicle, array $attributes): Vehicle
    {
        DriverApplicationState::assertVehicleEditable($profile->status, $vehicle);

        if (filled($attributes['plateNumber'] ?? null)) {
            $this->assertPlateIsFree($attributes['plateNumber'], exceptVehicleId: $vehicle->id);
        }

        return DB::transaction(function () use ($profile, $vehicle, $attributes): Vehicle {
            $vehicle->fill($this->columns($attributes));
            $vehicle->save();

            if ($vehicle->wasChanged()) {
                $this->clearRejection->execute($profile, $vehicle, VehicleRejectedItem::Details);
            }

            return $vehicle;
        });
    }

    /**
     * Switching the active vehicle. Done in one transaction so the unique
     * index never sees two active rows and the driver is never left with none.
     */
    /**
     * @param  list<array{membershipId: string, toWeekday: string}>  $moves
     * @param  list<array{commuteId: string, weekday: string, untilDate: string}>  $keepOldCar
     */
    public function activate(DriverProfile $profile, Vehicle $vehicle, array $moves = [], array $keepOldCar = []): Vehicle
    {
        if ($vehicle->verification_status !== VehicleVerificationStatus::Approved) {
            throw DomainException::of(ErrorCode::VehicleNotAllowed, fields: [
                'verificationStatus' => [$vehicle->verification_status?->value ?? 'pending'],
            ]);
        }

        return DB::transaction(function () use ($profile, $vehicle, $moves, $keepOldCar): Vehicle {
            $outgoing = $profile->vehicles()
                ->where('is_active', true)
                ->whereKeyNot($vehicle->id)
                ->get();

            $moving = $this->commutesOn($profile, $outgoing);
            $plan = SeatPlan::for($profile, $vehicle);

            foreach ($moves as $move) {
                $this->applyMove($plan, $move, $moving, $vehicle, $outgoing->first());
            }

            foreach ($moving as $offer) {
                if (($offer->operation ?? CommuteOperation::Running) !== CommuteOperation::Running) {
                    CreateCommuteOfferAction::assertCommuteFitsVehicle($offer, $vehicle);
                }

                $this->fitTrips($offer, $vehicle, $outgoing->firstWhere('id', $offer->vehicle_id), $keepOldCar);
            }

            $outgoing->each(fn (Vehicle $other) => $other->forceFill(['is_active' => false])->save());

            $vehicle->forceFill(['is_active' => true])->save();

            foreach ($moving as $offer) {
                $offer->forceFill(['vehicle_id' => $vehicle->getKey()])->save();
            }

            if ($outgoing->isNotEmpty()) {
                $this->tellRiders($moving, $vehicle);
            }

            return $vehicle;
        });
    }

    /**
     * @param  array{days: list<array{commuteId: string, weekday: string, riders: list<array{membershipId: string, canMoveTo: list<string>}>}>}  $plan
     * @param  array{membershipId: string, toWeekday: string}  $move
     * @param  Collection<int, CommuteOffer>  $moving
     */
    private function applyMove(array $plan, array $move, Collection $moving, Vehicle $vehicle, ?Vehicle $previous): void
    {
        foreach ($plan['days'] as $day) {
            foreach ($day['riders'] as $rider) {
                if ($rider['membershipId'] !== $move['membershipId']) {
                    continue;
                }

                if (! in_array($move['toWeekday'], $rider['canMoveTo'], true)) {
                    throw DomainException::of(ErrorCode::CarChangeDropsRiders, fields: ['moves' => [$move['membershipId']]]);
                }

                $offer = $moving->firstWhere('id', $day['commuteId'])->loadMissing('driverProfile.user');
                $request = SeatRequest::query()->lockForUpdate()->findOrFail($rider['membershipId']);

                $this->seatMoves->move($request, $offer, Weekday::from($day['weekday']), Weekday::from($move['toWeekday']), $vehicle, $previous);

                return;
            }
        }

        throw DomainException::of(ErrorCode::ValidationFailed, fields: ['moves' => [$move['membershipId']]]);
    }

    /**
     * @param  list<array{commuteId: string, weekday: string, untilDate: string}>  $keepOldCar
     */
    private function fitTrips(CommuteOffer $offer, Vehicle $vehicle, ?Vehicle $previous, array $keepOldCar): void
    {
        $seats = SeatPlan::seatsOn($offer, $vehicle);
        $kept = [];

        foreach ($keepOldCar as $keep) {
            if ($keep['commuteId'] !== (string) $offer->id || $previous === null) {
                continue;
            }

            $kept[$keep['weekday']] = $keep['untilDate'];
            $today = now('Africa/Cairo')->toDateString();

            CommuteVehicleSchedule::query()->updateOrCreate(['commute_offer_id' => $offer->id, 'weekday' => $keep['weekday'], 'from_date' => $today], ['vehicle_id' => $previous->id]);
            CommuteVehicleSchedule::query()->updateOrCreate(
                ['commute_offer_id' => $offer->id, 'weekday' => $keep['weekday'], 'from_date' => CarbonImmutable::parse($keep['untilDate'])->addDay()->toDateString()],
                ['vehicle_id' => $vehicle->id],
            );
        }

        foreach (SeatPlan::futureTrips($offer) as $trip) {
            $weekday = Weekday::of($trip->trip_date)->value;

            if (isset($kept[$weekday]) && $trip->trip_date->toDateString() <= $kept[$weekday]) {
                continue;
            }

            $trip = ScheduledTrip::query()->lockForUpdate()->findOrFail($trip->id);

            if ((int) $trip->seats_taken > $seats) {
                throw DomainException::of(ErrorCode::CarChangeDropsRiders, fields: [
                    'commuteId' => [(string) $offer->getKey()],
                    'date' => [$trip->trip_date->toDateString()],
                    'over' => [(string) ((int) $trip->seats_taken - $seats)],
                ]);
            }

            $trip->forceFill(['seats_total' => min((int) $trip->seats_total, $seats)])->save();
        }

        $offer->forceFill(['seats_total' => min((int) ($offer->seats_total ?? $seats), $seats)])->save();
        $offer->weekdaySchedules()->whereNotNull('seats_total')->where('seats_total', '>', $seats)->update(['seats_total' => $seats]);
    }

    /**
     * @param  Collection<int, CommuteOffer>  $offers
     */
    private function tellRiders(Collection $offers, Vehicle $vehicle): void
    {
        $offers->each(fn (CommuteOffer $offer) => $offer->setRelation('vehicle', $vehicle)->load('vehicleSchedule.vehicle'));
        $bookings = $offers->flatMap(fn (CommuteOffer $offer) => DisplaceConfirmedBookingsAction::futureConfirmedBookings($offer)->each(fn (Booking $booking) => $booking->scheduledTrip->setRelation('commuteOffer', $offer->loadMissing('driverProfile.user'))));

        foreach ($bookings->groupBy('passenger_user_id') as $userId => $hers) {
            $sorted = $hers->sortBy(fn (Booking $booking) => $booking->scheduledTrip->departure_at);
            $onNewCar = $sorted->first(fn (Booking $booking): bool => (string) CarOnDay::for($booking->scheduledTrip->commuteOffer, $booking->scheduledTrip)?->getKey() === (string) $vehicle->getKey());
            $onNewCar?->forceFill(['vehicle_changed_at' => now()])->saveQuietly();
            $first = $onNewCar ?? $sorted->first();

            if ($first->passenger === null) {
                continue;
            }

            Notifier::send($first->passenger, NotificationType::VehicleChanging, params: [
                'name' => (string) ($first->scheduledTrip->commuteOffer?->driverProfile?->user?->public_first_name ?? ''),
                'make' => (string) $vehicle->make,
                'model' => (string) $vehicle->model,
                'colour' => (string) $vehicle->colour,
            ], data: [
                'bookingId' => (string) $first->getKey(),
                'commuteId' => (string) $first->scheduledTrip->commute_offer_id,
                'fromDate' => $first->scheduledTrip->trip_date->toDateString(),
            ], dedupeKey: "vehicle_changing:{$vehicle->getKey()}:{$userId}");
        }
    }

    private function commutesOn(DriverProfile $profile, $outgoing)
    {
        if ($outgoing->isEmpty()) {
            return collect();
        }

        return CommuteOffer::query()
            ->where('driver_profile_id', $profile->user_id)
            ->whereIn('vehicle_id', $outgoing->modelKeys())
            ->whereNot('status', CommuteOfferStatus::Archived->value)
            ->get();
    }

    private function assertPlateIsFree(string $plateNumber, ?string $exceptVehicleId = null): void
    {
        // Checked here as well as by the unique index: the index gives a
        // database error, and this gives the applicant an answer they can act
        // on. The index remains the thing that makes it true under a race.
        if (DuplicateDetector::plateTaken($plateNumber, $exceptVehicleId)) {
            throw DomainException::of(ErrorCode::DriverDuplicateDetected);
        }
    }

    /**
     * `verification_status` and `is_active` are absent on purpose: a vehicle
     * must never be able to declare itself approved, and activation is its own
     * operation with its own atomicity.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function columns(array $attributes): array
    {
        $map = [
            'make' => 'make',
            'model' => 'model',
            'year' => 'year',
            'colour' => 'colour',
            'plateNumber' => 'plate_number',
            'seats' => 'seats',
            'transmission' => 'transmission',
            'fuelType' => 'fuel_type',
            'hasAc' => 'declared_ac',
        ];

        $columns = [];

        foreach ($map as $input => $column) {
            if (array_key_exists($input, $attributes)) {
                $columns[$column] = $attributes[$input];
            }
        }

        return $columns;
    }
}
