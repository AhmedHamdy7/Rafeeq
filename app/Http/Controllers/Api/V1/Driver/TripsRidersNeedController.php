<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Matching\Actions\DraftFromRidersNeedAction;
use App\Domains\Matching\Models\DemandTrip;
use App\Domains\Matching\Support\TripsRidersNeed;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Driver\TripsRidersNeedRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TripsRidersNeedController extends Controller
{
    public function index(TripsRidersNeedRequest $request): JsonResponse
    {
        $page = TripsRidersNeed::page($request->near(), $request->validated('cursor'));

        return ApiResponse::success(['total' => $page['total'], 'items' => $page['items']], meta: ['nextCursor' => $page['nextCursor']]);
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function show(string $clusterKey): JsonResponse
    {
        $trip = DemandTrip::query()->find($clusterKey) ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(TripsRidersNeed::detail($trip));
    }

    #[ApiErrors(ErrorCode::NotFound, ErrorCode::DriverNotEligible, ErrorCode::ValidationFailed)]
    public function draft(Request $request, string $clusterKey, DraftFromRidersNeedAction $action): JsonResponse
    {
        $trip = DemandTrip::query()->find($clusterKey) ?? throw DomainException::of(ErrorCode::NotFound);
        $profile = DriverProfile::query()->whereKey($request->user()->id)->first() ?? throw DomainException::of(ErrorCode::DriverNotEligible);
        $offer = $action->execute($profile, $trip);

        return ApiResponse::success([
            'commuteId' => (string) $offer->id,
            'status' => $offer->status->value,
            'wayBack' => [
                'enabled' => false,
                'riders' => $trip->way_back_riders,
                'leaveAtLocal' => $trip->way_back_leave === null ? null : substr((string) $trip->way_back_leave, 0, 5),
            ],
        ], status: 201);
    }
}
