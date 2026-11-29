<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CancelCommuteDayAction
{
    public function __construct(private CancelTripDayAction $days) {}

    /**
     * @param  Collection<int, ScheduledTrip>  $trips
     * @return array{0: Collection<int, ScheduledTrip>, 1: UndoToken}
     */
    public function execute(User $driver, Collection $trips, ?string $reason = null): array
    {
        if ($trips->isEmpty()) {
            throw DomainException::of(ErrorCode::TripNotCancellable, fields: ['date' => ['NO_DRIVES']]);
        }

        return DB::transaction(fn (): array => Undo::run($driver, UndoableAction::CommuteDayCancel, fn (): array => CardChanges::batch(function () use ($driver, $trips, $reason): array {
            $ids = $trips->map(fn (ScheduledTrip $trip): string => (string) $trip->getKey())->sort()->values()->all();
            $snapshot = self::snapshot($ids);

            $cancelled = collect($ids)->map(fn (string $id) => $this->days->execute(ScheduledTrip::query()->findOrFail($id), $driver, $reason));

            return [$cancelled, $snapshot];
        })));
    }

    /**
     * @param  list<string>  $tripIds
     * @return array<string, mixed>
     */
    private static function snapshot(array $tripIds): array
    {
        return [
            'trips' => ScheduledTrip::query()->whereKey($tripIds)->lockForUpdate()->orderBy('id')->get()
                ->map(fn (ScheduledTrip $trip): array => ['id' => (string) $trip->getKey(), 'seatsTaken' => (int) $trip->seats_taken])
                ->all(),
            'bookings' => Booking::query()
                ->whereIn('scheduled_trip_id', $tripIds)
                ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Confirmed->value])
                ->orderBy('id')
                ->get(['id', 'status', 'passenger_user_id'])
                ->map(fn (Booking $booking): array => [
                    'id' => (string) $booking->getKey(),
                    'status' => $booking->status->value,
                    'passengerId' => (string) $booking->passenger_user_id,
                ])
                ->all(),
            'offers' => SeatOffer::query()->whereIn('scheduled_trip_id', $tripIds)->open()->orderBy('id')->pluck('id')
                ->map(fn ($id): string => (string) $id)
                ->all(),
            'requests' => SeatRequest::query()
                ->whereIn('scheduled_trip_id', $tripIds)
                ->whereIn('status', [SeatRequestStatus::Pending->value, SeatRequestStatus::Waitlisted->value])
                ->orderBy('id')
                ->get(['id', 'status'])
                ->map(fn (SeatRequest $request): array => ['id' => (string) $request->getKey(), 'status' => $request->status->value])
                ->all(),
        ];
    }
}
