<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Support\FeeLines;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;

final readonly class RevertCommuteDayCancelAction implements RevertsAction
{
    public function __construct(private BuildNavigationItineraryAction $itinerary) {}

    public function revert(UndoToken $token): void
    {
        $payload = $token->payload_json;
        $trips = collect($payload['trips'] ?? []);
        $bookings = collect($payload['bookings'] ?? []);

        $current = ScheduledTrip::query()->whereKey($trips->pluck('id')->all())->lockForUpdate()->orderBy('id')->get()->keyBy('id');

        foreach ($trips as $trip) {
            if ($current->get($trip['id'])?->status !== ScheduledTripStatus::Cancelled) {
                throw DomainException::of(ErrorCode::UndoExpired);
            }
        }

        $stillCancelled = Booking::query()
            ->whereKey($bookings->pluck('id')->all())
            ->where('status', BookingStatus::CancelledByDriver->value)
            ->count();

        if ($stillCancelled !== $bookings->count()) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        foreach ($trips as $trip) {
            ScheduledTrip::query()->whereKey($trip['id'])->update([
                'status' => ScheduledTripStatus::Scheduled->value,
                'cancelled_reason' => null,
                'cancelled_by' => null,
                'seats_taken' => (int) $trip['seatsTaken'],
            ]);

            $this->itinerary->bump((string) $trip['id']);
        }

        foreach ($bookings->groupBy('status') as $status => $rows) {
            Booking::query()->whereKey($rows->pluck('id')->all())->update([
                'status' => BookingStatus::from((string) $status)->value,
                'cancelled_at' => null,
                'cancelled_reason' => null,
                'cancel_code' => null,
            ]);
        }

        if (($payload['offers'] ?? []) !== []) {
            SeatOffer::query()->whereKey($payload['offers'])->update([
                'status' => SeatOfferStatus::Open->value,
                'closed_at' => null,
                'closed_reason' => null,
            ]);
        }

        foreach (collect($payload['requests'] ?? [])->groupBy('status') as $status => $rows) {
            SeatRequest::query()->whereKey($rows->pluck('id')->all())->update([
                'status' => SeatRequestStatus::from((string) $status)->value,
            ]);
        }

        $passengers = $bookings->pluck('passengerId')->unique()->values()->all();

        $driverId = (string) Booking::query()->whereKey($bookings->pluck('id')->first())->value('driver_profile_id');

        foreach ($passengers as $passengerId) {
            FeeLines::refresh($passengerId);
            OwedRides::refresh($passengerId, $driverId);
        }

        UserState::bump([...$passengers, (string) $token->user_id]);
    }
}
