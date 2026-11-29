<?php

namespace App\Http\Controllers\Api\V1\Testing;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Actions\DecideUnpaidRideAction;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\TestAccounts;
use App\Domains\Trip\Actions\EveningCheckAction;
use App\Domains\Trip\Support\LeaveNowReminders;
use App\Domains\Trip\Support\PlateDay;
use App\Domains\Trip\Support\RideDaySettings;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Testing\DecideUnpaidRideRequest;
use App\Http\Requests\Testing\PlateDayRequest;
use App\Http\Resources\UnpaidRideResource;
use App\Http\Responses\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TestingRideDayController extends Controller
{
    private const int EVENING_CHECK_DAYS = 3;

    #[ApiErrors(ErrorCode::Forbidden)]
    public function eveningCheck(Request $request, EveningCheckAction $action): JsonResponse
    {
        $user = TestAccounts::assertAllowed($request->user());
        $now = CarbonImmutable::now();
        $until = $now->addDays(self::EVENING_CHECK_DAYS)->toDateString();

        $bookings = Booking::query()
            ->where('passenger_user_id', $user->id)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereNull('attendance_answer')
            ->whereHas('scheduledTrip', fn ($query) => $query
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->whereBetween('trip_date', [$now->toDateString(), $until]))
            ->with('scheduledTrip.commuteSchedule', 'scheduledTrip.commuteOffer.driverProfile.user')
            ->get();

        $riders = 0;

        foreach ($bookings as $booking) {
            Booking::query()->whereKey($booking->getKey())->update(['evening_check_sent_at' => null]);
            $riders += $action->checkRiders($booking->scheduledTrip, $now, (string) $booking->getKey());
        }

        $trips = ScheduledTrip::query()
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('driver_profile_id', $user->id)->select('id'))
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->whereBetween('trip_date', [$now->toDateString(), $until])
            ->whereHas('bookings', fn ($query) => $query->where('status', BookingStatus::Confirmed->value))
            ->with(['commuteSchedule', 'commuteOffer.driverProfile.user'])
            ->get();

        $drivers = 0;

        foreach ($trips as $trip) {
            ScheduledTrip::query()->whereKey($trip->getKey())->update(['drive_tomorrow_sent_at' => null]);
            $drivers += $action->summarise($trip, $now) ? 1 : 0;
        }

        return ApiResponse::success(['riders' => $riders, 'drivers' => $drivers]);
    }

    #[ApiErrors(ErrorCode::Forbidden, ErrorCode::NotFound)]
    public function leaveReminders(Request $request, string $trip, LeaveNowReminders $reminders): JsonResponse
    {
        $user = TestAccounts::assertAllowed($request->user());

        $target = ScheduledTrip::query()
            ->whereKey($trip)
            ->with(['tripSession', 'commuteSchedule', 'commuteOffer.driverProfile.user', 'commuteOffer.vehicle'])
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        $drives = $target->commuteOffer?->driver_profile_id === $user->id;
        $hers = Booking::query()->where('scheduled_trip_id', $target->getKey())->where('passenger_user_id', $user->id)->value('id');

        if (! $drives && $hers === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $now = CarbonImmutable::now();

        Booking::query()
            ->where('scheduled_trip_id', $target->getKey())
            ->when(! $drives, fn ($query) => $query->whereKey($hers))
            ->update(['leave_now_sent_at' => null]);

        $riders = $reminders->forTrip($target, $now, force: true, onlyBookingId: $drives ? null : (string) $hers);
        $driver = false;

        if ($drives) {
            ScheduledTrip::query()->whereKey($target->getKey())->update(['leave_reminder_sent_at' => null]);
            $driver = $reminders->remindDriver($target->refresh(), $now, RideDaySettings::driverLeaveReminderMinutes(), force: true);
        }

        return ApiResponse::success(['riders' => $riders, 'driver' => $driver]);
    }

    #[ApiErrors(ErrorCode::Forbidden, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function plateDay(PlateDayRequest $request): JsonResponse
    {
        $user = TestAccounts::assertAllowed($request->user());

        $booking = Booking::query()
            ->whereKey((string) $request->validated('bookingId'))
            ->where(fn ($query) => $query->where('passenger_user_id', $user->id)->orWhere('driver_profile_id', $user->id))
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        PlateDay::force((string) $booking->getKey());

        return ApiResponse::success(['bookingId' => (string) $booking->getKey(), 'plateDay' => true]);
    }

    #[ApiErrors(ErrorCode::Forbidden, ErrorCode::Conflict, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function decideUnpaid(DecideUnpaidRideRequest $request, string $entry, DecideUnpaidRideAction $action): JsonResponse
    {
        $user = TestAccounts::assertAllowed($request->user());

        $ride = UnpaidRide::query()
            ->whereKey($entry)
            ->where(fn ($query) => $query->where('passenger_user_id', $user->id)->orWhere('driver_user_id', $user->id))
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(new UnpaidRideResource($action->execute($ride, (string) $request->validated('decision'))));
    }
}
