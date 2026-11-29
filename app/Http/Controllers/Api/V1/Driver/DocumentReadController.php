<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Support\CarLicencePapers;
use App\Domains\Driver\Support\SeatsOffered;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Contracts\DocumentReader;
use App\Domains\Verification\Support\DocumentReadLimit;
use App\Domains\Verification\Support\ImageSanitiser;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Driver\ReadDocumentRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

final class DocumentReadController extends Controller
{
    #[ApiErrors(
        ErrorCode::ValidationFailed,
        ErrorCode::DocumentExpired,
        ErrorCode::DocumentUnreadable,
        ErrorCode::DocumentDimensionsTooLarge,
        ErrorCode::TooManyRequests,
    )]
    public function __invoke(ReadDocumentRequest $request, DocumentReader $reader, ImageSanitiser $sanitiser): JsonResponse
    {
        DocumentReadLimit::assert((string) $request->user()->id);

        $kind = (string) $request->validated('kind');
        $image = $sanitiser->sanitise((string) $request->file('image')?->get());
        $read = $reader->read($image['contents'], $kind, (string) $request->validated('side'));

        if ($read->hasEnded()) {
            throw DomainException::of(ErrorCode::DocumentExpired, fields: ['expiredOn' => [(string) $read->expiresOn]]);
        }

        $car = DriverProfile::query()->whereKey($request->user()->id)->first()?->vehicles()->with('documents')->orderByDesc('is_active')->orderByDesc('created_at')->first();

        return ApiResponse::success([
            ...$read->toArray(),
            'seatsOnLicence' => ($kind === 'car_licence' ? $read->seats : null) ?? CarLicencePapers::seats($car),
            'seatsOffered' => SeatsOffered::by((string) $request->user()->id),
        ]);
    }
}
