<?php

namespace App\Domains\Matching\Support;

use App\Domains\Booking\Support\AutoBook;
use App\Domains\Booking\Support\PickupEta;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Support\WalkEstimate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;

final class TripPage
{
    private const int NEW_DRIVER_DAYS = 60;

    /**
     * @return array{fullName: ?string, drivingSince: ?string, isNew: bool, joinedMonth: ?string, checks: list<string>}
     */
    public static function driver(CommuteOffer $offer): array
    {
        $user = $offer->driverProfile->user;
        $firstLive = CommuteOffer::query()
            ->where('driver_profile_id', $offer->driver_profile_id)
            ->whereNotNull('published_at')
            ->min('published_at');

        $checks = [];
        $verifications = $user->relationLoaded('verifications') ? $user->verifications : $user->verifications()->get();

        foreach ([['government_id', VerificationType::GovernmentId], ['driving_licence', VerificationType::DrivingLicence]] as [$key, $type]) {
            if ($verifications->contains(fn ($verification): bool => $verification->type === $type && $verification->status === VerificationStatus::Approved)) {
                $checks[] = $key;
            }
        }

        if ($offer->vehicle?->isApproved()) {
            $checks[] = 'vehicle';
        }

        return [
            'fullName' => $user->full_name,
            'drivingSince' => $firstLive === null ? null : substr((string) $firstLive, 0, 7),
            'isNew' => $user->created_at !== null && $user->created_at->gt(now()->subDays(self::NEW_DRIVER_DAYS)),
            'joinedMonth' => $user->created_at?->format('Y-m'),
            'checks' => $checks,
        ];
    }

    /**
     * @param  list<ScheduledTrip>  $upcoming
     * @return list<array{weekday: string, state: string, nextDate: ?string}>
     */
    public static function days(CommuteOffer $offer, array $upcoming): array
    {
        $mask = DaysMask::fromBits((int) ($offer->schedule?->days_mask ?? 0));
        $days = [];

        foreach (Weekday::cases() as $weekday) {
            $next = collect($upcoming)->first(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === $weekday);

            $days[] = [
                'weekday' => $weekday->value,
                'state' => match (true) {
                    ! $mask->includes($weekday->bit()) => 'no_drive',
                    $next !== null && (int) $next->seats_taken >= (int) $next->seats_total => 'full',
                    default => 'seat',
                },
                'nextDate' => $next?->trip_date->toDateString(),
            ];
        }

        return $days;
    }

    public static function instantBook(CommuteOffer $offer, ?User $viewer): bool
    {
        return $viewer !== null && (bool) $offer->auto_book_enabled && AutoBook::riderOf($viewer);
    }

    /**
     * @return array{commuteId: string, leaveAtLocal: ?string, daysMask: int, pricePiastres: ?int, days: list<array{weekday: string, state: string, nextDate: ?string}>}|null
     */
    public static function linkedReturn(CommuteOffer $offer): ?array
    {
        if ($offer->isReturn()) {
            return null;
        }

        $linked = $offer->relationLoaded('returnCommute') ? $offer->returnCommute : $offer->returnCommute()->with('schedule')->first();

        if ($linked === null || $linked->status !== CommuteOfferStatus::Active) {
            return null;
        }

        $trips = ScheduledTrip::query()
            ->where('commute_offer_id', $linked->id)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->orderBy('departure_at')
            ->limit(14)
            ->get()
            ->all();

        return [
            'commuteId' => (string) $linked->id,
            'leaveAtLocal' => isset($trips[0]) ? $trips[0]->departure_local?->format('H:i') : substr((string) $linked->schedule?->departure_time, 0, 5),
            'daysMask' => (int) ($linked->schedule?->days_mask ?? 0),
            'pricePiastres' => $linked->seat_price_piastres === null ? null : (int) $linked->seat_price_piastres,
            'days' => self::days($linked, $trips),
        ];
    }

    /**
     * @param  list<ScheduledTrip>  $upcoming
     * @return array{stopId: string, label: ?string, walkMinutes: ?int, walkIsEstimate: bool, pickupLocal: ?string}|null
     */
    public static function pickup(GeoQueryEngine $geo, CommuteOffer $offer, array $upcoming, ?string $stopId, ?Coordinate $origin): ?array
    {
        $stop = $stopId === null ? null : $offer->locations->first(fn ($location): bool => (string) $location->id === $stopId
            && in_array($location->type, [CommuteLocationType::Origin, CommuteLocationType::Pickup], true));

        if ($stop === null) {
            return null;
        }

        $point = new Coordinate((float) $stop->lat, (float) $stop->lng);
        $trip = $upcoming[0] ?? null;
        $at = $trip === null ? null : PickupEta::alongRoute($geo, $offer, $trip, $point);

        return [
            'stopId' => (string) $stop->id,
            'label' => $stop->address,
            'walkMinutes' => $origin === null ? null : WalkEstimate::between($origin, $point)->minutes,
            'walkIsEstimate' => true,
            'pickupLocal' => $trip === null || $at === null ? null : substr((string) PickupEta::local($trip, $at), 11, 5),
        ];
    }
}
