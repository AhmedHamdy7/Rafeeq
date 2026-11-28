<?php

namespace App\Http\Controllers\Api\V1\Booking;

use App\Domains\Booking\Actions\SwapRiderAction;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Booking\PreviewSwapRequest;
use App\Http\Requests\Booking\StoreSwapRequest;
use App\Http\Resources\CommuteSwapResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SwapController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound, ErrorCode::SwapRiderNotBooked)]
    public function preview(PreviewSwapRequest $request, string $commute, SwapRiderAction $action): JsonResponse
    {
        return ApiResponse::success($action->preview($this->myCommute($request, $commute), $request->validated())->toArray());
    }

    #[ApiErrors(ErrorCode::NotFound, ErrorCode::SwapRiderNotBooked, ErrorCode::SwapTooLate)]
    public function store(StoreSwapRequest $request, string $commute, SwapRiderAction $action): JsonResponse
    {
        [$swap, $undo] = $action->execute($this->myCommute($request, $commute), $request->user(), $request->validated());

        return ApiResponse::success(
            new CommuteSwapResource($swap->load('inSeatRequest.passenger', 'outMembership.user')),
            status: 201,
            meta: ['undo' => $undo->toUndo()],
        );
    }

    private function myCommute(Request $request, string $commute): CommuteOffer
    {
        return CommuteOffer::query()
            ->whereKey($commute)
            ->where('driver_profile_id', $request->user()->id)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
