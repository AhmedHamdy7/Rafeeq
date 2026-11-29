<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Driver\Support\DriverDrives;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\ReadConnection;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Driver\DriverDrivesWeekRequest;
use App\Http\Responses\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DriverDrivesController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $driverId = (string) $request->user()->id;

        return ReadConnection::run(fn (): JsonResponse => ApiResponse::success(DriverDrives::aggregate($driverId)));
    }

    public function today(Request $request): JsonResponse
    {
        return ApiResponse::success(DriverDrives::today((string) $request->user()->id));
    }

    #[ApiErrors(ErrorCode::ValidationFailed)]
    public function week(DriverDrivesWeekRequest $request): JsonResponse
    {
        $from = $request->validated('from');

        return ApiResponse::success(DriverDrives::week(
            (string) $request->user()->id,
            is_string($from) ? $from : CarbonImmutable::now(DriverDrives::TIMEZONE)->toDateString(),
        ));
    }
}
