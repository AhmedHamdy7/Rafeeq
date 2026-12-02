<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Geo\Support\PopularDestinations;
use App\Http\Controllers\Controller;
use App\Http\Requests\Geo\PopularPlacesRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

final class PopularPlaceController extends Controller
{
    public function index(PopularPlacesRequest $request): JsonResponse
    {
        return ApiResponse::success(PopularDestinations::forHome($request->point()));
    }
}
