<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Support\EarningsMonth;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Driver\DriverEarningsRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

final class DriverEarningsController extends Controller
{
    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function show(DriverEarningsRequest $request): JsonResponse
    {
        $driverId = (string) $request->user()->id;

        if (! DriverProfile::query()->whereKey($driverId)->exists()) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $month = $request->month();
        $totals = EarningsMonth::totals($driverId, $month);
        $cursor = $request->validated('cursor');

        return ApiResponse::success([
            'month' => $totals['month'],
            'keptPiastres' => $totals['keptPiastres'],
            'rides' => $totals['rides'],
            'weeks' => $totals['weeks'],
            'pastDrives' => EarningsMonth::pastDrives($driverId, $month, is_string($cursor) ? $cursor : null, (int) $request->validated('perPage', EarningsMonth::PAGE)),
        ]);
    }
}
