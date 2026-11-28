<?php

namespace App\Http\Resources;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Support\PickupEta;
use App\Domains\Booking\Support\SeatApproval;
use App\Domains\Booking\Support\SeatGroupApproval;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SeatApproval|SeatGroupApproval $resource
 */
final class SeatApprovalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $group = $this->resource instanceof SeatGroupApproval ? $this->resource : new SeatGroupApproval([$this->resource]);
        $approval = $group->first();

        $otherLegs = [];

        foreach (array_slice($group->approvals, 1) as $leg) {
            $otherLegs[] = [
                'seatRequest' => new SeatRequestResource($leg->request),
                'bookings' => BookingResource::collection($leg->bookings),
                'skippedDays' => self::skipped($leg),
                'waitlisted' => false,
            ];
        }

        foreach ($group->waitlisted as $leg) {
            $otherLegs[] = [
                'seatRequest' => new SeatRequestResource($leg),
                'bookings' => BookingResource::collection([]),
                'skippedDays' => [],
                'waitlisted' => true,
            ];
        }

        return [
            'seatRequest' => new SeatRequestResource($approval->request),
            'membership' => new GroupMemberResource($approval->member),
            'bookings' => BookingResource::collection($approval->bookings),
            'seatedDays' => count($approval->bookings),
            'skippedDays' => self::skipped($approval),
            'bookedInstantly' => (bool) $approval->request->booked_instantly,
            'requestGroupId' => $approval->request->request_group_id,
            'otherLegs' => $otherLegs,
            'firstRide' => self::firstRide($approval),
        ];
    }

    /**
     * @return list<array{date: string, tripDate: string, reason: string, code: ?string, waitlisted: bool}>
     */
    private static function skipped(SeatApproval $approval): array
    {
        $skipped = [];

        foreach ($approval->skipped as $date => $reason) {
            $skipped[] = [
                'date' => $date,
                'tripDate' => $date,
                'reason' => $reason,
                'code' => $approval->codes[$date] ?? null,
                'waitlisted' => $reason === SeatApproval::FULL,
            ];
        }

        return $skipped;
    }

    /**
     * @return array{date: string, pickupLocal: ?string, stopLabel: ?string, seatsTaken: int, seatsTotal: int, keepPiastres: ?int}|null
     */
    private static function firstRide(SeatApproval $approval): ?array
    {
        $trips = ScheduledTrip::query()
            ->with('commuteOffer')
            ->whereKey(array_map(fn (Booking $booking): string => (string) $booking->scheduled_trip_id, $approval->bookings))
            ->orderBy('departure_at')
            ->get();

        $trip = $trips->first();
        $first = $trip === null ? null : collect($approval->bookings)->first(fn (Booking $booking): bool => $booking->scheduled_trip_id === $trip->id);

        if ($trip === null) {
            return null;
        }

        $request = $approval->request;
        $pickupAt = $trip->commuteOffer === null || $request->requested_pickup_lat === null ? null : PickupEta::alongRoute(
            app(GeoQueryEngine::class),
            $trip->commuteOffer,
            $trip,
            new Coordinate((float) $request->requested_pickup_lat, (float) $request->requested_pickup_lng),
        );

        return [
            'date' => $trip->trip_date->toDateString(),
            'pickupLocal' => $pickupAt === null ? null : substr((string) PickupEta::local($trip, $pickupAt), 11, 5),
            'stopLabel' => $request->requested_pickup_label,
            'seatsTaken' => (int) $trip->seats_taken,
            'seatsTotal' => (int) $trip->seats_total,
            'keepPiastres' => $first->driver_amount_snapshot_piastres === null ? null : (int) $first->driver_amount_snapshot_piastres,
        ];
    }
}
