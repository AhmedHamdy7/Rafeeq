<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Card\Support\NextBoundary;
use App\Domains\Shared\Support\ReadConnection;
use App\Http\Controllers\Controller;
use App\Http\Resources\Home\RidesOverview;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RidesOverviewController extends Controller
{
    public function __invoke(Request $request, RidesOverview $overview, NextBoundary $boundary): JsonResponse
    {
        return ReadConnection::run(fn (): JsonResponse => ApiResponse::success($overview->payload($request, $boundary)));
    }
}
