<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Commute\Actions\CancelCommuteDayAction;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Support\CommuteDays;
use App\Domains\Commute\Support\TripPair;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Commute\CancelCommuteDayRequest;
use App\Http\Responses\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CommuteDayController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound)]
    public function upcoming(Request $request, string $commute): JsonResponse
    {
        return ApiResponse::success(['days' => CommuteDays::upcoming(TripPair::of($this->owned($request, $commute)))]);
    }

    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function cancelPreview(CancelCommuteDayRequest $request, string $commute, string $date): JsonResponse
    {
        $pair = TripPair::of($this->owned($request, $commute));

        return ApiResponse::success(CommuteDays::cancelPreview($pair, CommuteDays::tripsOn($pair, self::date($date), $request->legs())));
    }

    #[ApiErrors(ErrorCode::TripNotCancellable, ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function cancel(CancelCommuteDayRequest $request, string $commute, string $date, CancelCommuteDayAction $action): JsonResponse
    {
        $pair = TripPair::of($this->owned($request, $commute));
        $trips = CommuteDays::tripsOn($pair, self::date($date), $request->legs());
        $preview = CommuteDays::cancelPreview($pair, $trips);

        [, $undo] = $action->execute($request->user(), $trips, $request->validated('reason'));

        return ApiResponse::success([
            'date' => self::date($date),
            'legs' => $trips->map(fn ($trip): array => [
                'leg' => $pair->leg((string) $trip->commute_offer_id),
                'tripId' => (string) $trip->getKey(),
                'ridersTold' => $trip->bookings->count(),
            ])->values()->all(),
            'feePiastres' => $preview['feePiastres'],
            'notice' => $preview['notice'],
        ], meta: ['undo' => $undo->toUndo()]);
    }

    private function owned(Request $request, string $commuteId): CommuteOffer
    {
        return CommuteOffer::query()
            ->where('driver_profile_id', $request->user()->id)
            ->whereKey($commuteId)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private static function date(string $date): string
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (\Throwable) {
            $parsed = false;
        }

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: ['date' => [__('validation.date_format', ['attribute' => 'date', 'format' => 'Y-m-d'])]]);
        }

        return $date;
    }
}
