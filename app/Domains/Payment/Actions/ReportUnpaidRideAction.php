<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CashStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Enums\UnpaidRideStatus;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\DebtNotices;
use App\Domains\Payment\Support\OwedRides;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\RideDaySettings;
use App\Domains\Trip\Support\TripPlan;
use App\Domains\Trip\Support\TripSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class ReportUnpaidRideAction
{
    public function execute(Booking $booking): UnpaidRide
    {
        $this->assertReportable($booking);

        return DB::transaction(function () use ($booking): UnpaidRide {
            $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->cash_status === CashStatus::Paid || UnpaidRide::query()->where('booking_id', $locked->getKey())->exists()) {
                throw self::refused('already_reported');
            }

            $locked->forceFill(['cash_status' => CashStatus::Unpaid->value])->save();

            $ride = new UnpaidRide;
            $ride->forceFill([
                'booking_id' => $locked->getKey(),
                'passenger_user_id' => $locked->passenger_user_id,
                'driver_user_id' => $locked->driver_profile_id,
                'amount_piastres' => (int) $locked->price_snapshot_piastres,
                'status' => UnpaidRideStatus::Open->value,
                'settle_by' => now()->addDays(RideDaySettings::unpaidRideSettleDays()),
            ])->save();

            OwedRides::refresh((string) $locked->passenger_user_id, (string) $locked->driver_profile_id);
            TripPlan::bump((string) $locked->scheduled_trip_id);

            $ride->refresh();
            $this->tellHer($locked, $ride);

            CardChanges::of((string) $locked->passenger_user_id, CardKind::UnpaidEntry, (string) $ride->getKey())
                ->add((string) $locked->driver_profile_id, CardKind::Booking, (string) $locked->getKey())
                ->flush();

            return $ride;
        });
    }

    public static function droppedOffAt(Booking $booking): ?CarbonImmutable
    {
        $out = Attendance::query()->whereKey($booking->getKey())->value('checked_out_at');

        if ($out !== null) {
            return CarbonImmutable::parse($out);
        }

        $completed = TripSession::query()->where('scheduled_trip_id', $booking->scheduled_trip_id)->value('completed_at');

        return $completed === null ? null : CarbonImmutable::parse($completed);
    }

    /**
     * Whether the driver may still report this ride unpaid now: the same rule the report runs.
     */
    public function canReport(Booking $booking): bool
    {
        try {
            $this->assertReportable($booking);
        } catch (DomainException) {
            return false;
        }

        return true;
    }

    private function assertReportable(Booking $booking): void
    {
        if (! in_array($booking->status, [BookingStatus::Completed, BookingStatus::EndedEarly], true)) {
            throw self::refused('not_ridden');
        }

        if ($booking->cash_status === CashStatus::Paid) {
            throw self::refused('marked_paid');
        }

        $droppedOff = self::droppedOffAt($booking);

        if ($droppedOff === null || $droppedOff->addHours(TripSettings::disputeWindowHours())->isPast()) {
            throw self::refused('window_closed');
        }

        if (UnpaidRide::query()->where('booking_id', $booking->getKey())->exists()) {
            throw self::refused('already_reported');
        }
    }

    private function tellHer(Booking $booking, UnpaidRide $ride): void
    {
        $passenger = User::query()->find($booking->passenger_user_id);
        $driver = User::query()->find($booking->driver_profile_id);

        if ($passenger === null) {
            return;
        }

        $booking->loadMissing('scheduledTrip');

        Notifier::send($passenger, NotificationType::UnpaidReported, params: [
            'name' => $driver?->public_first_name ?? '',
            'amount' => DebtNotices::egp((int) $ride->amount_piastres),
            'date' => $booking->scheduledTrip?->trip_date?->format('j/n') ?? '',
        ], data: [
            'unpaidRideId' => (string) $ride->getKey(),
            'bookingId' => (string) $booking->getKey(),
            'settleBookingId' => (string) ($ride->settle_booking_id ?? ''),
            'amountPiastres' => (string) $ride->amount_piastres,
        ], dedupeKey: "unpaid_reported:{$ride->getKey()}");
    }

    private static function refused(string $reason): DomainException
    {
        return DomainException::of(ErrorCode::UnpaidReportNotAllowed, fields: ['reason' => [$reason]]);
    }
}
