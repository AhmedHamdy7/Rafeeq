<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Support\ChangeProposalCardState;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Support\ChangeAnswerDeadline;
use App\Domains\Commute\Support\ChangeImpact;
use App\Domains\Commute\Support\ChangeTerms;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ChangeProposal
 */
final class ChangeProposalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->resource->getKey(),
            'commuteId' => (string) $this->commute_offer_id,
            'linkedCommuteId' => $this->linked_commute_offer_id === null ? null : (string) $this->linked_commute_offer_id,
            'direction' => $this->resource->loadMissing('commuteOffer')->commuteOffer?->direction->value,
            'status' => strtoupper($this->status->value),
            'effectiveFrom' => $this->effective_from->toDateString(),
            'note' => $this->note,
            'changes' => self::terms($this->changes),
            'previous' => self::terms($this->previous),
            'appliedAt' => $this->applied_at?->toIso8601String(),
            'withdrawnAt' => $this->withdrawn_at?->toIso8601String(),
            'createdAt' => $this->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $terms
     * @return array{daysMask: int|null, weekdays: list<string>|null, arriveByLocal: string|null, leaveAtLocal: string|null, pickupPoints: list<array{lat: float, lng: float, address: string|null}>|null}
     */
    private static function terms(?array $terms): array
    {
        $points = null;

        if (isset($terms['pickupPoints']) && is_array($terms['pickupPoints'])) {
            $points = [];

            foreach ($terms['pickupPoints'] as $point) {
                $points[] = [
                    'lat' => (float) ($point['lat'] ?? 0),
                    'lng' => (float) ($point['lng'] ?? 0),
                    'address' => isset($point['address']) ? (string) $point['address'] : (isset($point['label']) ? (string) $point['label'] : null),
                ];
            }
        }

        $mask = isset($terms['daysMask']) ? (int) $terms['daysMask'] : null;
        $weekdays = null;

        if ($mask !== null) {
            $weekdays = [];

            foreach (Weekday::inMask($mask) as $day) {
                $weekdays[] = $day->value;
            }
        }

        return [
            'daysMask' => $mask,
            'weekdays' => $weekdays,
            'arriveByLocal' => isset($terms['arriveByLocal']) ? (string) $terms['arriveByLocal'] : null,
            'leaveAtLocal' => isset($terms['leaveAtLocal']) ? (string) $terms['leaveAtLocal'] : null,
            'pickupPoints' => $points,
        ];
    }

    /**
     * @param  array<int, ChangeProposal>  $proposals
     * @return list<array<string, mixed>>
     */
    public static function forDriver(array $proposals): array
    {
        $items = [];

        foreach ($proposals as $proposal) {
            $riders = [];
            $counts = ['keep' => 0, 'waiting' => 0, 'leave' => 0];

            foreach ($proposal->riders->sortBy('id') as $rider) {
                $response = $rider->response->forDriver();
                $counts[$response]++;
                $weekdays = [];

                foreach ($rider->weekdayCodes() as $day) {
                    $weekdays[] = $day;
                }

                $legs = [];

                foreach ((array) $rider->legs as $leg) {
                    $legs[] = (string) $leg;
                }

                $riders[] = [
                    'firstName' => $rider->passenger?->public_first_name,
                    'legs' => $legs,
                    'weekdays' => $weekdays,
                    'response' => $response,
                    'respondedAt' => $rider->responded_at?->toIso8601String(),
                    'answerBy' => $rider->answer_by->toIso8601String(),
                    'lastRideDate' => $rider->response === ChangeRiderResponse::Leave ? $rider->last_ride_date?->toDateString() : null,
                ];
            }

            $items[] = [
                ...(new self($proposal))->toArray(request()),
                'affectedCount' => count($riders),
                'keepCount' => $counts['keep'],
                'leaveCount' => $counts['leave'],
                'waitingCount' => $counts['waiting'],
                'riders' => $riders,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public static function forPassenger(ChangeProposal $proposal, ChangeProposalRider $rider): array
    {
        $proposal->loadMissing('commuteOffer.driverProfile.user');
        $times = $proposal->status->isLive()
            ? (app(ChangeImpact::class)->riders(ChangeTerms::fromProposal($proposal), onlyUserId: (string) $rider->passenger_user_id)[(string) $rider->passenger_user_id]['perLeg'] ?? [])
            : [];
        $going = $times[CommuteDirection::Going->value] ?? null;
        $return = $times[CommuteDirection::Return->value] ?? null;
        $pickup = $times[$proposal->commuteOffer?->direction->value] ?? $going ?? $return;
        $booking = self::herBooking($proposal, $rider);
        $weekdays = [];

        foreach ($rider->weekdayCodes() as $day) {
            $weekdays[] = $day;
        }

        $legs = [];

        foreach ((array) $rider->legs as $leg) {
            $legs[] = (string) $leg;
        }

        return [
            ...(new self($proposal))->toArray(request()),
            'card' => ChangeProposalCardState::forPassenger($proposal->status, $rider->response, $rider->updated_at)->toArray(),
            'driver' => ['firstName' => $proposal->commuteOffer?->driverProfile?->user?->public_first_name],
            'response' => $rider->response->forPassenger(),
            'respondedAt' => $rider->responded_at?->toIso8601String(),
            'answerBy' => $rider->answer_by->toIso8601String(),
            'answerByLocal' => $rider->answer_by->setTimezone(ChangeAnswerDeadline::TIMEZONE)->format('Y-m-d H:i:s'),
            'legs' => $legs,
            'weekdays' => $weekdays,
            'lastRideIfLeaving' => $rider->last_ride_date?->toDateString(),
            'myPickup' => $pickup === null ? null : [
                'label' => $booking?->pickup_label === null ? null : (string) $booking->pickup_label,
                'previousPickupLocal' => $pickup['previousPickupLocal'],
                'newPickupLocal' => $pickup['newPickupLocal'],
            ],
            'pricePiastres' => $booking === null ? null : (int) $booking->price_snapshot_piastres,
            'previousArrivalLocal' => $going['previousTimeLocal'] ?? null,
            'newArrivalLocal' => $going['newTimeLocal'] ?? null,
            'previousLeaveLocal' => $return['previousTimeLocal'] ?? null,
            'newLeaveLocal' => $return['newTimeLocal'] ?? null,
        ];
    }

    private static function herBooking(ChangeProposal $proposal, ChangeProposalRider $rider): ?Booking
    {
        $commutes = array_values(array_filter([$proposal->commute_offer_id, $proposal->linked_commute_offer_id]));

        return Booking::query()
            ->where('bookings.passenger_user_id', $rider->passenger_user_id)
            ->whereIn('bookings.status', [BookingStatus::Confirmed->value, BookingStatus::Completed->value])
            ->whereHas('scheduledTrip', fn ($query) => $query->whereIn('commute_offer_id', $commutes))
            ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
            ->orderByRaw('scheduled_trips.commute_offer_id = ? desc', [$proposal->commute_offer_id])
            ->orderByDesc('scheduled_trips.trip_date')
            ->select('bookings.*')
            ->first();
    }
}
