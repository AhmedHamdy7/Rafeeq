<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Commute\Actions\SummariseDriverOnboardingAction;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DriverOnboardingSummaryController extends Controller
{
    public function __invoke(Request $request, SummariseDriverOnboardingAction $action): JsonResponse
    {
        return ApiResponse::success($action->execute($request->user()));
    }
}
