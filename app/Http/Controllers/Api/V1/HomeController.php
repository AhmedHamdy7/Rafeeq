<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Card\Support\NextBoundary;
use App\Domains\Shared\Support\ReadConnection;
use App\Http\Controllers\Controller;
use App\Http\Resources\Home\DriverHome;
use App\Http\Resources\Home\PassengerHome;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HomeController extends Controller
{
    public function passenger(Request $request, PassengerHome $home, NextBoundary $boundary): JsonResponse
    {
        return ReadConnection::run(fn (): JsonResponse => ApiResponse::success($home->payload($request, $boundary)));
    }

    public function driver(Request $request, DriverHome $home, NextBoundary $boundary): JsonResponse
    {
        return ReadConnection::run(fn (): JsonResponse => ApiResponse::success($home->payload($request, $boundary)));
    }
}
