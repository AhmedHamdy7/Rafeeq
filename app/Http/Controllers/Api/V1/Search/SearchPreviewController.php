<?php

namespace App\Http\Controllers\Api\V1\Search;

use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Matching\Support\SearchCounts;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Matching\SearchCommutesRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Throwable;

final class SearchPreviewController extends Controller
{
    #[ApiErrors(ErrorCode::TooManyDates)]
    public function __invoke(SearchCommutesRequest $request, GeoQueryEngine $geo): JsonResponse
    {
        $criteria = $request->criteria();

        try {
            $route = $geo->routeBetween($criteria->origin, $criteria->destination);
            $road = [
                'km' => round($route->distance->metres / 1000, 1),
                'minutes' => (int) ceil($route->durationSeconds / 60),
                'polyline' => $route->polyline,
            ];
        } catch (Throwable) {
            $road = null;
        }

        return ApiResponse::success([
            'route' => $road,
            'count' => SearchCounts::count($request->user(), $criteria->toArray()),
        ]);
    }
}
