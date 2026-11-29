<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteType;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Commute\Support\RideRules;
use App\Domains\Commute\Support\RouteSettings;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\AccountRideRules;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\Distance;

/**
 * Opens a commute as a draft (Chapter 4 steps 1, 2, 5, 6, 7).
 *
 * The route and schedule arrive through their own Actions, because each is a
 * whole thing that has to be validated together. What lands here is everything
 * that is a single value: type, vehicle, direction, seats, audience and the
 * tolerances.
 *
 * 🔒 Not the price. The seat price is automatic (P-1, PAY-42, D-0016): the
 * server computes it from the route and the car when days are generated, and a
 * draft has no price until it is published.
 */
final readonly class CreateCommuteOfferAction
{
    /**
     * @param  array<string, mixed>  $attributes  validated upstream
     */
    public function execute(DriverProfile $profile, array $attributes): CommuteOffer
    {
        self::assertDriverMayDraft($profile);
        $vehicle = self::draftVehicle($profile, $attributes['vehicleId'] ?? null);

        $usual = AccountRideRules::query()->find($profile->user_id) === null
            ? new RideRules(acOn: ! CommuteGuards::carHasNoAc($vehicle))
            : AccountRideRules::rulesFor((string) $profile->user_id);

        $rules = $usual->with($attributes['rules'] ?? []);

        if (! isset($attributes['rules']['acOn']) && CommuteGuards::carHasNoAc($vehicle)) {
            $rules = $rules->with(['acOn' => false]);
        }

        CommuteGuards::assertDriverMayUseAudience((string) $profile->user_id, $rules->audience());
        CommuteGuards::assertCarAllowsAc($vehicle, $rules->acOn);

        $offer = new CommuteOffer;

        $offer->fill([
            'driver_profile_id' => $profile->user_id,
            'vehicle_id' => $vehicle?->id,
            'commute_type' => $attributes['commuteType'] ?? CommuteType::Recurring->value,
            'direction' => (CommuteDirection::fromInput($attributes['direction'] ?? null) ?? CommuteDirection::Going)->value,
            'seats_total' => self::draftSeats($vehicle, $attributes['seatsTotal'] ?? null),
            /*
             * The platform's limits at the time, stored for history only (C-1, COM-31). Nothing
             * reads these columns to decide anything: every check asks RouteSettings, so an admin
             * moving a limit moves it for every commute at once.
             */
            'max_detour_minutes' => RouteSettings::maxTripDetourMinutes(),
            'max_walk_minutes' => Distance::fromMetres(RouteSettings::matchRadiusMeters())->asWalkTime()->minutes,
            'audience' => $rules->audience()->value,
            'min_trust_level' => $attributes['minTrustLevel'] ?? 0,
            'allows_custom_pickup' => $attributes['allowsCustomPickup'] ?? true,
        ]);

        // Not fillable: a commute must never be able to declare itself published
        // by including a status in the request that created it.
        $offer->status = CommuteOfferStatus::Draft->value;

        $offer->save();

        $rules->applyTo($offer);

        return $offer;
    }

    public static function assertDriverMayDraft(DriverProfile $profile): void
    {
        if ($profile->status === DriverProfileStatus::Suspended) {
            throw self::notEligible($profile);
        }
    }

    private static function notEligible(DriverProfile $profile): DomainException
    {
        return DomainException::of(
            ErrorCode::DriverNotEligible,
            message: $profile->status === DriverProfileStatus::Suspended ? __('errors.DRIVER_SUSPENDED') : null,
            fields: ['driver' => [strtoupper($profile->status->value)]],
        );
    }

    public static function draftVehicle(DriverProfile $profile, ?string $vehicleId): ?Vehicle
    {
        if ($vehicleId === null) {
            return $profile->activeVehicle()->first();
        }

        return $profile->vehicles()->whereKey($vehicleId)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    public static function draftSeats(?Vehicle $vehicle, ?int $requested): ?int
    {
        $approved = $vehicle?->approved_seats;

        if ($requested !== null && $approved !== null) {
            self::assertSeatsFitVehicle($vehicle, $requested);
        }

        return $requested ?? $approved;
    }

    /**
     * Chapter 4 opens by assuming "an approved driver with one active verified
     * vehicle". Checked rather than assumed, because a driver can be suspended
     * or let their licence lapse between being approved and publishing.
     */
    public static function assertDriverMayPublish(DriverProfile $profile): void
    {
        if ($profile->status === DriverProfileStatus::ExpiredDocuments) {
            throw DomainException::of(ErrorCode::LicenceExpired);
        }

        if ($profile->status !== DriverProfileStatus::Approved) {
            throw self::notEligible($profile);
        }

        if (! $profile->hasValidLicence()) {
            throw DomainException::of(ErrorCode::LicenceExpired);
        }
    }

    /**
     * Chapter 4 §2: only approved vehicles are shown, and the rule is that the
     * vehicle "must be approved and active".
     */
    public static function usableVehicle(DriverProfile $profile, string $vehicleId, ?Vehicle $loaded = null): Vehicle
    {
        $vehicle = $loaded !== null && $loaded->getKey() === $vehicleId && $loaded->driver_profile_id === $profile->user_id
            ? $loaded
            : $profile->vehicles()->whereKey($vehicleId)->first();

        // 404-shaped for someone else's vehicle, so a vehicle id cannot be
        // probed for existence (Bible §6, IDOR).
        if ($vehicle === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if ($vehicle->verification_status !== VehicleVerificationStatus::Approved || ! $vehicle->is_active) {
            throw DomainException::of(ErrorCode::CommuteVehicleUnavailable);
        }

        return $vehicle;
    }

    /**
     * Seats offered can never exceed the seats an admin approved on the car (C-3, PROF-28, COM-30).
     *
     * 🔴 `approved_seats`, not `seats`. `seats` is what the driver typed on the vehicle form, an
     * entry for the reviewer to check (PROF-30); the approved count is the reviewer's answer — the
     * seats with working belts that may be sold — and the only number that limits a commute.
     *
     * A car nobody has reviewed has no approved seats, and is refused with its own code rather than
     * a "0 seats" message: the driver has nothing to correct, he is waiting for a review.
     */
    public static function assertSeatsFitVehicle(Vehicle $vehicle, int $seatsTotal): void
    {
        $approved = $vehicle->approved_seats;

        if ($approved === null) {
            throw DomainException::of(ErrorCode::VehicleSeatsNotApproved, fields: [
                'vehicleId' => [$vehicle->getKey()],
            ]);
        }

        if ($seatsTotal < 1 || $seatsTotal > $approved) {
            throw DomainException::of(ErrorCode::CommuteSeatsExceedApproved, fields: [
                'seatsTotal' => [__('commute.seats.exceeds_approved', ['approved' => $approved])],
                'approvedSeats' => [(string) $approved],
            ]);
        }
    }

    /**
     * The same check for a whole commute: its own seat count and every weekday that offers a
     * different one (C-3: "seats per day ≤ approved seats"). Used wherever a commute meets a car —
     * publishing, swapping the vehicle, activating a replacement, duplicating.
     */
    public static function assertCommuteFitsVehicle(CommuteOffer $offer, Vehicle $vehicle): void
    {
        $perDay = $offer->weekdaySchedules()->pluck('seats_total');

        if ($perDay->isEmpty() || $perDay->contains(null)) {
            self::assertSeatsFitVehicle($vehicle, (int) ($offer->seats_total ?? $vehicle->approved_seats));
        }

        foreach ($perDay->filter(fn ($seats) => $seats !== null) as $seats) {
            self::assertSeatsFitVehicle($vehicle, (int) $seats);
        }
    }
}
