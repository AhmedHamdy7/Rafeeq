<?php

namespace App\Http\Controllers\Api\V1\Undo;

use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Actions\UndoAction;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class UndoController extends Controller
{
    #[ApiErrors(ErrorCode::UndoExpired, ErrorCode::NotFound)]
    public function __invoke(Request $request, string $token, UndoAction $undo): JsonResponse
    {
        $undone = $undo->execute($request->user(), $token);

        return ApiResponse::success([
            'action' => $undone->action->value,
            'undoneAt' => $undone->undone_at?->toIso8601String(),
        ]);
    }
}
