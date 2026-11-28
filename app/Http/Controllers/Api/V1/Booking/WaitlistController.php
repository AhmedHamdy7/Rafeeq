<?php

namespace App\Http\Controllers\Api\V1\Booking;

use App\Domains\Booking\Actions\LeaveWaitingListAction;
use App\Domains\Booking\Actions\RemoveFromWaitingListAction;
use App\Domains\Booking\Actions\WithdrawSeatOfferAction;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\DriverSeatOffers;
use App\Domains\Booking\Support\WaitingListByDay;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Booking\ListDriverSeatOffersRequest;
use App\Http\Resources\SeatOfferResource;
use App\Http\Resources\SeatRequestResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WaitlistController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound)]
    public function byDay(Request $request, string $commute): JsonResponse
    {
        $offer = CommuteOffer::query()
            ->whereKey($commute)
            ->where('driver_profile_id', $request->user()->id)
            ->with('schedule')
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(WaitingListByDay::for($offer));
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function remove(Request $request, string $seatRequest, RemoveFromWaitingListAction $action): JsonResponse
    {
        $target = SeatRequest::query()
            ->whereKey($seatRequest)
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('driver_profile_id', $request->user()->id)->select('id'))
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        [$removed, $undo] = $action->execute($target, $request->user());

        return ApiResponse::success(
            new SeatRequestResource($removed->load(SeatRequestResource::driverRelations())),
            meta: ['undo' => $undo->toUndo()],
        );
    }

    public function offers(ListDriverSeatOffersRequest $request): JsonResponse
    {
        return ApiResponse::success(DriverSeatOffers::rounds($request->user()->id, $request->statuses()));
    }

    #[ApiErrors(ErrorCode::NotFound, ErrorCode::SeatOfferClosed)]
    public function withdrawOffer(Request $request, string $offer, WithdrawSeatOfferAction $action): JsonResponse
    {
        $target = SeatOffer::query()
            ->whereKey($offer)
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->whereIn('commute_offer_id', CommuteOffer::query()
                    ->where('driver_profile_id', $request->user()->id)
                    ->select('id'))
                ->select('id'))
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(new SeatOfferResource($action->execute($target)->load(SeatOfferResource::relations())));
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function leaveDay(Request $request, string $seatRequest, string $weekday, LeaveWaitingListAction $action): JsonResponse
    {
        $day = Weekday::tryFrom($weekday) ?? throw DomainException::of(ErrorCode::NotFound);

        $mine = SeatRequest::query()
            ->where('passenger_user_id', $request->user()->id)
            ->whereKey($seatRequest)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $left = $action->execute($mine, $day);

        return ApiResponse::success(new SeatRequestResource($left->load(SeatRequestResource::passengerRelations())));
    }
}
