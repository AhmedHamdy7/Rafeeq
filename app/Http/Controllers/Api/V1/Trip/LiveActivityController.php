<?php

namespace App\Http\Controllers\Api\V1\Trip;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Actions\RegisterLiveActivityAction;
use App\Domains\Trip\Models\LiveActivity;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Trip\RegisterLiveActivityRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LiveActivityController extends Controller
{
    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function storeForBooking(RegisterLiveActivityRequest $request, string $booking, RegisterLiveActivityAction $action): JsonResponse
    {
        $hers = $this->hers($request, $booking);

        return ApiResponse::success($this->view($action->forBooking(
            $request->user(),
            (string) $hers->getKey(),
            (string) $hers->scheduled_trip_id,
            (string) $request->validated('platform'),
            (string) $request->validated('pushToken'),
            $request->validated('fcmToken') === null ? null : (string) $request->validated('fcmToken'),
        )), status: 201);
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function destroyForBooking(Request $request, string $booking, RegisterLiveActivityAction $action): JsonResponse
    {
        $hers = $this->hers($request, $booking);

        return ApiResponse::success(['ended' => $action->end($request->user(), ['booking_id' => (string) $hers->getKey()])]);
    }

    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function storeForTrip(RegisterLiveActivityRequest $request, string $trip, RegisterLiveActivityAction $action): JsonResponse
    {
        $driven = $this->driven($request, $trip);

        return ApiResponse::success($this->view($action->forTrip(
            $request->user(),
            (string) $driven->getKey(),
            (string) $request->validated('platform'),
            (string) $request->validated('pushToken'),
            $request->validated('fcmToken') === null ? null : (string) $request->validated('fcmToken'),
        )), status: 201);
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function destroyForTrip(Request $request, string $trip, RegisterLiveActivityAction $action): JsonResponse
    {
        $driven = $this->driven($request, $trip);

        return ApiResponse::success(['ended' => $action->end($request->user(), ['scheduled_trip_id' => (string) $driven->getKey()])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function view(LiveActivity $activity): array
    {
        return [
            'id' => (string) $activity->getKey(),
            'bookingId' => $activity->booking_id === null ? null : (string) $activity->booking_id,
            'tripId' => $activity->scheduled_trip_id === null ? null : (string) $activity->scheduled_trip_id,
            'platform' => $activity->platform,
            'endedAt' => $activity->ended_at?->toIso8601String(),
        ];
    }

    private function hers(Request $request, string $bookingId): Booking
    {
        return Booking::query()
            ->whereKey($bookingId)
            ->where('passenger_user_id', $request->user()->id)
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function driven(Request $request, string $tripId): ScheduledTrip
    {
        return ScheduledTrip::query()
            ->whereKey($tripId)
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('driver_profile_id', $request->user()->id)->select('id'))
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
