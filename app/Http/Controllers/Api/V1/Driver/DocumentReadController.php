<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Contracts\DocumentReader;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Driver\ReadDocumentRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

final class DocumentReadController extends Controller
{
    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::DocumentExpired)]
    public function __invoke(ReadDocumentRequest $request, DocumentReader $reader): JsonResponse
    {
        $read = $reader->read((string) $request->file('image')?->get(), (string) $request->validated('kind'), (string) $request->validated('side'));

        if ($read->hasEnded()) {
            throw DomainException::of(ErrorCode::DocumentExpired, fields: ['expiredOn' => [(string) $read->expiresOn]]);
        }

        return ApiResponse::success($read->toArray());
    }
}
