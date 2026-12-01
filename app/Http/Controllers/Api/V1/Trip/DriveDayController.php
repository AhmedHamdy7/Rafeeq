<?php

namespace App\Http\Controllers\Api\V1\Trip;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Actions\ReportUnpaidRideAction;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Actions\DeclareRunningLateAction;
use App\Domains\Trip\Actions\TickCashAction;
use App\Domains\Trip\Support\CashSummary;
use App\Domains\Trip\Support\TripPlan;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Trip\RunningLateRequest;
use App\Http\Requests\Trip\TickCashRequest;
use App\Http\Resources\CashSummaryResource;
use App\Http\Resources\TripPlanResource;
use App\Http\Resources\UnpaidRideResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DriveDayController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound)]
    public function plan(Request $request, string $trip): JsonResponse
    {
        return ApiResponse::success(new TripPlanResource(TripPlan::for($this->driven($request, $trip))));
    }

    #[ApiErrors(ErrorCode::RunningLateCap, ErrorCode::RunningLateTooLate, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function runningLatePreview(RunningLateRequest $request, string $trip, DeclareRunningLateAction $action): JsonResponse
    {
        return ApiResponse::success($action->preview($this->driven($request, $trip), (int) $request->validated('minutes')));
    }

    #[ApiErrors(ErrorCode::RunningLateCap, ErrorCode::RunningLateTooLate, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function runningLate(RunningLateRequest $request, string $trip, DeclareRunningLateAction $action): JsonResponse
    {
        return ApiResponse::success($action->execute($this->driven($request, $trip), (int) $request->validated('minutes')));
    }

    /**
     * GET /v1/trips/{trip}/cash — the run's cash and riders as the POST answers them (TDone, TDoneOwed).
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function cashSummary(Request $request, string $trip): JsonResponse
    {
        return ApiResponse::success(new CashSummaryResource(CashSummary::for($this->driven($request, $trip))));
    }

    #[ApiErrors(ErrorCode::BookingNotCancellable, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function cash(TickCashRequest $request, string $trip, TickCashAction $action): JsonResponse
    {
        $scheduled = $this->driven($request, $trip);

        $action->execute($scheduled, (string) $request->validated('bookingId'), (bool) $request->validated('paid'));

        return ApiResponse::success(new CashSummaryResource(CashSummary::for($scheduled->refresh())));
    }

    #[ApiErrors(ErrorCode::UnpaidReportNotAllowed, ErrorCode::NotFound)]
    public function unpaidReport(Request $request, string $booking, ReportUnpaidRideAction $action): JsonResponse
    {
        $target = Booking::query()
            ->whereKey($booking)
            ->where('driver_profile_id', $request->user()->id)
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(new UnpaidRideResource($action->execute($target)), status: 201);
    }

    private function driven(Request $request, string $tripId): ScheduledTrip
    {
        return ScheduledTrip::query()
            ->whereKey($tripId)
            ->whereIn('commute_offer_id', CommuteOffer::query()
                ->where('driver_profile_id', $request->user()->id)
                ->select('id'))
            ->with(['commuteSchedule', 'commuteOffer', 'tripSession'])
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
