<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Domains\Identity\Actions\SaveAccountRideRulesAction;
use App\Domains\Identity\Models\AccountRideRules;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Account\SaveRideRulesRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RideRulesController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(AccountRideRules::rulesFor((string) $request->user()->id)->toArray());
    }

    #[ApiErrors(ErrorCode::WomenOnlyNotAllowed, ErrorCode::ValidationFailed)]
    public function update(SaveRideRulesRequest $request, SaveAccountRideRulesAction $action): JsonResponse
    {
        return ApiResponse::success($action->execute($request->user(), $request->validated())->toArray());
    }
}
