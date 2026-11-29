<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Domains\Identity\Actions\ChangePhoneAction;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Account\ChangePhoneRequest;
use App\Http\Requests\Account\VerifyPhoneChangeRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

final class PhoneChangeController extends Controller
{
    #[ApiErrors(ErrorCode::PhoneTaken, ErrorCode::ValidationFailed, ErrorCode::TooManyRequests)]
    public function start(ChangePhoneRequest $request, ChangePhoneAction $action): JsonResponse
    {
        return ApiResponse::success($action->start($request->user(), $request->phone(), $request->ip()), status: 201);
    }

    #[ApiErrors(ErrorCode::OtpChallengeNotFound, ErrorCode::OtpInvalid, ErrorCode::PhoneTaken)]
    public function verify(VerifyPhoneChangeRequest $request, ChangePhoneAction $action): JsonResponse
    {
        return ApiResponse::success(new UserResource($action->confirm($request->user(), (string) $request->validated('code'))));
    }
}
