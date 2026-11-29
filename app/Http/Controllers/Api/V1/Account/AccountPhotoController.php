<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Domains\Identity\Actions\ProfilePhotoAction;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Support\DocumentStorage;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Account\UploadProfilePhotoRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountPhotoController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request): StreamedResponse
    {
        $path = $request->user()->photo_path;
        $disk = app(DocumentStorage::class)->disk();

        if ($path === null || ! $disk->exists($path)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $disk->response($path, headers: [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    #[ApiErrors(ErrorCode::ValidationFailed)]
    public function store(UploadProfilePhotoRequest $request, ProfilePhotoAction $action): JsonResponse
    {
        $user = $action->upload($request->user(), $request->file('photo'));

        return ApiResponse::success([
            'state' => $user->photo_status->value,
            'rejectionReason' => $user->photo_rejection_reason,
            'url' => url('/api/v1/account/photo'),
        ], status: 201);
    }

    public function destroy(Request $request, ProfilePhotoAction $action): JsonResponse
    {
        $action->remove($request->user());

        return ApiResponse::success(['deleted' => true]);
    }
}
