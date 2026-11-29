<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Domains\Identity\Actions\DeleteUserPlaceAction;
use App\Domains\Identity\Actions\SaveUserPlaceAction;
use App\Domains\Identity\Models\UserPlace;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Account\SaveUserPlaceRequest;
use App\Http\Resources\UserPlaceResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class UserPlaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success(UserPlaceResource::collection(UserPlace::query()
            ->where('user_id', $request->user()->id)
            ->orderByRaw("FIELD(kind, 'home', 'work', 'other')")
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()));
    }

    #[ApiErrors(ErrorCode::PlaceKindTaken)]
    public function store(SaveUserPlaceRequest $request, SaveUserPlaceAction $action): JsonResponse
    {
        return ApiResponse::success(new UserPlaceResource($action->execute($request->user(), $request->place())), status: 201);
    }

    #[ApiErrors(ErrorCode::NotFound, ErrorCode::PlaceKindTaken)]
    public function update(SaveUserPlaceRequest $request, string $place, SaveUserPlaceAction $action): JsonResponse
    {
        return ApiResponse::success(new UserPlaceResource($action->execute($request->user(), $request->place(), $this->owned($request, $place))));
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function destroy(Request $request, string $place, DeleteUserPlaceAction $action): JsonResponse
    {
        $action->execute($this->owned($request, $place));

        return ApiResponse::success(['deleted' => true]);
    }

    private function owned(Request $request, string $id): UserPlace
    {
        return UserPlace::query()->where('user_id', $request->user()->id)->whereKey($id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
