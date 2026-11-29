<?php

namespace App\Http\Controllers\Api\V1\Booking;

use App\Domains\Booking\Actions\SeatMoveAction;
use App\Domains\Booking\Models\Booking;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SeatMoveController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound, ErrorCode::CarChangeDropsRiders)]
    public function decline(Request $request, string $booking, SeatMoveAction $action): JsonResponse
    {
        $target = Booking::query()->whereKey($booking)->where('passenger_user_id', $request->user()->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $move = $action->decline($target, $request->user());

        return ApiResponse::success([
            'declined' => true,
            'weekday' => $move->from_weekday->value,
        ]);
    }
}
