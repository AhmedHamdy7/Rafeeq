<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Enums\TripSessionStatus;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\RideDaySettings;

final readonly class CloseOpenDropOffsAction
{
    public function __construct(private DropOffPassengerAction $dropOff) {}

    public function sweep(): int
    {
        $closed = 0;

        $open = Attendance::query()
            ->whereIn('status', [AttendanceStatus::Present->value, AttendanceStatus::Late->value])
            ->whereNotNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->whereHas('booking', fn ($query) => $query
                ->where('status', BookingStatus::Confirmed->value)
                ->whereHas('scheduledTrip.tripSession', fn ($session) => $session
                    ->where('current_status', TripSessionStatus::Completed->value)
                    ->where('completed_at', '<=', now()->subHours(RideDaySettings::openDropoffCloseHours()))))
            ->limit(200)
            ->pluck('booking_id');

        foreach ($open as $bookingId) {
            $booking = Booking::query()->find($bookingId);
            $session = $booking === null ? null : TripSession::query()->where('scheduled_trip_id', $booking->scheduled_trip_id)->first();

            if ($booking === null || $session === null) {
                continue;
            }

            $this->dropOff->closeAfterDrive($session, $booking);
            $closed++;
        }

        return $closed;
    }
}
