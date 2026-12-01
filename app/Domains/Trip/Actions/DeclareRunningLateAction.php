<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Reliability\Enums\ReliabilityEventCause;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Reliability\Support\LateDrive;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Support\RideDaySettings;
use App\Domains\Trip\Support\RunningLate;
use App\Domains\Trip\Support\TripPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class DeclareRunningLateAction
{
    public function __construct(private BuildNavigationItineraryAction $itinerary) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(ScheduledTrip $trip, int $minutes): array
    {
        [$stops, $bookings] = $this->context($trip);

        $this->assertAllowed($trip, $stops, $minutes);

        return RunningLate::preview($trip, $stops, $bookings, (int) $trip->running_late_minutes + $minutes);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(ScheduledTrip $trip, int $minutes): array
    {
        [$stops, $bookings] = $this->context($trip);

        $this->assertAllowed($trip, $stops, $minutes);

        return DB::transaction(function () use ($trip, $minutes, $stops, $bookings): array {
            $locked = ScheduledTrip::query()->lockForUpdate()->findOrFail($trip->getKey());
            $total = (int) $locked->running_late_minutes + $minutes;

            if ($total > RideDaySettings::runningLateMaxMinutes()) {
                throw $this->capped($locked);
            }

            $locked->forceFill([
                'running_late_minutes' => $total,
                'running_late_at' => now(),
            ])->save();

            TripPlan::bump((string) $locked->getKey());

            $this->recordOneLateDrive($locked);

            $preview = RunningLate::preview($locked, $stops, $bookings, $total);
            $driver = $locked->loadMissing('commuteOffer.driverProfile.user')->commuteOffer?->driverProfile?->user;
            $changes = new CardChanges;

            foreach ($preview['riders'] as $rider) {
                $booking = $bookings->get($rider['bookingId']);

                if (! $booking?->passenger instanceof User) {
                    continue;
                }

                Notifier::send($booking->passenger, NotificationType::DriverRunningLate, params: [
                    'name' => $driver?->public_first_name ?? '',
                    'minutes' => (string) $total,
                    'time' => $rider['newPickupLocal'] === null ? '' : substr((string) $rider['newPickupLocal'], 11, 5),
                ], data: [
                    'bookingId' => (string) $booking->getKey(),
                    'tripId' => (string) $locked->getKey(),
                    'minutes' => (string) $total,
                    'newPickupLocal' => (string) $rider['newPickupLocal'],
                    'newArrivalLocal' => (string) $preview['newArrivalLocal'],
                ], dedupeKey: "driver_running_late:{$booking->getKey()}:{$total}");

                $changes->add((string) $booking->passenger_user_id, CardKind::Booking, (string) $booking->getKey());
            }

            $changes->add((string) $locked->commuteOffer?->driver_profile_id, CardKind::Drive, (string) $locked->getKey())->flush();

            return $preview;
        });
    }

    private function recordOneLateDrive(ScheduledTrip $trip): void
    {
        $driverId = (string) $trip->commuteOffer?->driver_profile_id;

        $existing = ReliabilityEvent::query()
            ->where('user_id', $driverId)
            ->where('kind', ReliabilityEventKind::DriverLate->value)
            ->where('scheduled_trip_id', $trip->getKey())
            ->first();

        if ($existing !== null) {
            if ($existing->cause !== ReliabilityEventCause::LateDeclared) {
                $existing->forceFill(['cause' => ReliabilityEventCause::LateDeclared->value])->save();
            }

            return;
        }

        ReliabilityLedger::record(
            $driverId,
            ReliabilityEventKind::DriverLate,
            scheduledTripId: (string) $trip->getKey(),
            commuteOfferId: (string) $trip->commute_offer_id,
            cause: ReliabilityEventCause::LateDeclared,
            details: LateDrive::details($trip, (int) $trip->running_late_minutes),
        );
    }

    /**
     * @return array{0: Collection<int, NavigationStop>, 1: Collection<string, Booking>}
     */
    private function context(ScheduledTrip $trip): array
    {
        $trip->loadMissing(['commuteSchedule', 'commuteOffer']);

        $stops = $this->itinerary->forTrip($trip);

        $bookings = Booking::query()
            ->where('scheduled_trip_id', $trip->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->with('passenger')
            ->get()
            ->keyBy('id');

        return [$stops, $bookings];
    }

    private function assertAllowed(ScheduledTrip $trip, Collection $stops, int $minutes): void
    {
        if (! RunningLate::stillAllowed($trip, $stops)) {
            throw DomainException::of(ErrorCode::RunningLateTooLate);
        }

        if ((int) $trip->running_late_minutes + $minutes > RideDaySettings::runningLateMaxMinutes()) {
            throw $this->capped($trip);
        }
    }

    private function capped(ScheduledTrip $trip): DomainException
    {
        return DomainException::of(ErrorCode::RunningLateCap, fields: [
            'maxMinutes' => [(string) RideDaySettings::runningLateMaxMinutes()],
            'currentMinutes' => [(string) (int) $trip->running_late_minutes],
        ]);
    }
}
