<?php

namespace App\Http\Controllers\Api\V1\Testing;

use App\Domains\Geo\Actions\BuildPopularDestinationsAction;
use App\Domains\Matching\Actions\BuildDemandTripsAction;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\TestAccounts;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TestingDiscoveryController extends Controller
{
    #[ApiErrors(ErrorCode::ServiceUnavailable)]
    public function buildPopular(Request $request, BuildPopularDestinationsAction $action): JsonResponse
    {
        TestAccounts::assertAllowed($request->user());

        return ApiResponse::success(['rows' => $action->execute()]);
    }

    #[ApiErrors(ErrorCode::ServiceUnavailable)]
    public function buildTrips(Request $request, BuildDemandTripsAction $action): JsonResponse
    {
        TestAccounts::assertAllowed($request->user());

        return ApiResponse::success(['trips' => $action->execute()]);
    }
}
